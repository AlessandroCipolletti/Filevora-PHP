<?php

declare(strict_types=1);

namespace Filevora\Worker;

use Filevora\Server\FileService;
use Filevora\Support;

/**
 * Processing queue. Redis when REDIS_URL is set, otherwise a directory of JSON
 * jobs under the filesystem storage root. The PHP worker consumes either one.
 * BullMQ's internal Redis layout is not reused.
 */
final class Queue
{
    public function __construct(private FileService $files)
    {
    }

    /** @param array<string, mixed> $data */
    public function push(string $id, string $type, array $data, int $maxAttempts, int $delayMs = 0): array
    {
        $job = [
            'id' => $id,
            'type' => $type,
            'attempts' => 0,
            'maxAttempts' => $maxAttempts,
            'state' => 'queued',
            'runAfter' => time() + (int) floor($delayMs / 1000),
            'data' => $data,
            'error' => null,
            'result' => null,
            'createdAt' => Support::nowIso(),
            'updatedAt' => Support::nowIso(),
        ];
        $this->save($job);

        return $job;
    }

    /** @return array<string, mixed>|null */
    public function reserve(): ?array
    {
        if ($this->redisUrl() !== '') {
            return $this->redisReserve();
        }
        $dir = $this->dir();
        if (!is_dir($dir)) {
            return null;
        }
        foreach (glob($dir . '/*.json') ?: [] as $path) {
            $job = json_decode((string) file_get_contents($path), true);
            if (!is_array($job) || ($job['state'] ?? '') !== 'queued') {
                continue;
            }
            if (($job['runAfter'] ?? 0) > time()) {
                continue;
            }
            $job['state'] = 'processing';
            $job['attempts'] = (int) $job['attempts'] + 1;
            $job['updatedAt'] = Support::nowIso();
            file_put_contents($path, Support::json($job));

            return $job;
        }

        return null;
    }

    /** @param array<string, mixed> $job */
    public function ack(array $job, mixed $result = null): void
    {
        $job['state'] = 'succeeded';
        $job['result'] = $result;
        $job['updatedAt'] = Support::nowIso();
        $this->save($job);
    }

    /** @param array<string, mixed> $job */
    public function fail(array $job, string $error, bool $retry): void
    {
        if ($retry && (int) $job['attempts'] < (int) $job['maxAttempts']) {
            $delay = (int) ($this->files->config['queue']['backoffBaseMs'] ?? 1000) * (2 ** max(0, (int) $job['attempts'] - 1));
            $job['state'] = 'queued';
            $job['runAfter'] = time() + (int) ceil($delay / 1000);
        } else {
            $job['state'] = 'failed';
        }
        $job['error'] = $error;
        $job['updatedAt'] = Support::nowIso();
        $this->save($job);
    }

    /** @return array<string, mixed>|null */
    public function get(string $id): ?array
    {
        if ($this->redisUrl() !== '') {
            $raw = $this->redis(['GET', $this->redisKey($id)]);
            if (!is_string($raw) || $raw === '') {
                return null;
            }
            $job = json_decode($raw, true);

            return is_array($job) ? $job : null;
        }
        $path = $this->dir() . '/' . $this->safe($id) . '.json';
        if (!is_file($path)) {
            return null;
        }
        $job = json_decode((string) file_get_contents($path), true);

        return is_array($job) ? $job : null;
    }

    public function remove(string $id): void
    {
        $job = $this->get($id);
        if ($job === null) {
            return;
        }
        $job['state'] = 'cancelled';
        $job['updatedAt'] = Support::nowIso();
        $this->save($job);
    }

    /** @param array<string, mixed> $job */
    private function save(array $job): void
    {
        if ($this->redisUrl() !== '') {
            $this->redis(['SET', $this->redisKey((string) $job['id']), Support::json($job)]);
            if (($job['state'] ?? '') === 'queued') {
                $this->redis(['LPUSH', $this->redisList(), (string) $job['id']]);
            }

            return;
        }
        $dir = $this->dir();
        if (!is_dir($dir)) {
            mkdir($dir, 0700, true);
        }
        file_put_contents($dir . '/' . $this->safe((string) $job['id']) . '.json', Support::json($job));
    }

    private function redisReserve(): ?array
    {
        $id = $this->redis(['RPOP', $this->redisList()]);
        if (!is_string($id) || $id === '') {
            return null;
        }
        $job = $this->get($id);
        if ($job === null || ($job['state'] ?? '') === 'cancelled') {
            return null;
        }
        if (($job['runAfter'] ?? 0) > time()) {
            $this->redis(['LPUSH', $this->redisList(), $id]);

            return null;
        }
        $job['state'] = 'processing';
        $job['attempts'] = (int) $job['attempts'] + 1;
        $job['updatedAt'] = Support::nowIso();
        $this->redis(['SET', $this->redisKey($id), Support::json($job)]);

        return $job;
    }

    private function redisUrl(): string
    {
        return (string) ($this->files->config['queue']['redisUrl'] ?? '');
    }

    private function redisList(): string
    {
        return 'filevora:queue:wait';
    }

    private function redisKey(string $id): string
    {
        return 'filevora:job:' . $id;
    }

    private function dir(): string
    {
        $root = $this->files->storageRoot();

        return $root . '/.filevora/jobs';
    }

    private function safe(string $id): string
    {
        return preg_replace('/[^a-zA-Z0-9_-]/', '_', $id) ?? 'job';
    }

    private function redis(array $args): mixed
    {
        $url = parse_url($this->redisUrl());
        if ($url === false || empty($url['host'])) {
            throw \Filevora\fail('STORAGE_UNAVAILABLE', ['message' => 'REDIS_URL is not a valid URL.']);
        }
        $host = $url['host'];
        $port = (int) ($url['port'] ?? 6379);
        $socket = @fsockopen($host, $port, $errno, $err, 2.0);
        if ($socket === false) {
            throw \Filevora\fail('STORAGE_UNAVAILABLE', ['message' => 'Redis is unavailable.', 'context' => ['errno' => $errno]]);
        }
        stream_set_timeout($socket, 2);
        $payload = '*' . count($args) . "\r\n";
        foreach ($args as $arg) {
            $arg = (string) $arg;
            $payload .= '$' . strlen($arg) . "\r\n" . $arg . "\r\n";
        }
        fwrite($socket, $payload);
        $reply = $this->readResp($socket);
        if (!empty($url['pass']) && ($args[0] ?? '') !== 'AUTH') {
            // AUTH is issued by the caller when needed.
        }
        fclose($socket);
        if (is_string($reply) && str_starts_with($reply, 'ERR')) {
            throw \Filevora\fail('STORAGE_UNAVAILABLE', ['message' => 'Redis is unavailable.']);
        }
        if (($args[0] ?? '') === 'RPOP' && $reply === null && !empty($url['user'])) {
            return null;
        }

        return $reply;
    }

    /** @param resource $socket */
    private function readResp($socket): mixed
    {
        $line = fgets($socket);
        if ($line === false) {
            return null;
        }
        $line = rtrim($line, "\r\n");
        $prefix = $line[0] ?? '';
        $rest = substr($line, 1);
        return match ($prefix) {
            '+' => $rest,
            '-' => $rest,
            ':' => (int) $rest,
            '$' => $rest === '-1' ? null : $this->readBulk($socket, (int) $rest),
            default => $rest,
        };
    }

    /** @param resource $socket */
    private function readBulk($socket, int $length): string
    {
        $data = '';
        while (strlen($data) < $length) {
            $chunk = fread($socket, $length - strlen($data));
            if ($chunk === false || $chunk === '') {
                break;
            }
            $data .= $chunk;
        }
        fread($socket, 2);

        return $data;
    }
}
