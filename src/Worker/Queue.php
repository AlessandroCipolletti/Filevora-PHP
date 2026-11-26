<?php

declare(strict_types=1);

namespace Filevora\Worker;

use Filevora\Model\JobState;
use Filevora\Progress\Estimate;
use Filevora\Server\FileService;
use Filevora\Support;

/**
 * Processing queue and cross-process worker telemetry (live FFmpeg/download
 * progress and active runner PIDs).
 *
 * Redis is used when REDIS_URL is set; otherwise JSON files under the
 * filesystem storage root are used. BullMQ's internal Redis layout is not reused.
 */
final class Queue
{
    public function __construct(private FileService $files)
    {
    }

    /** @param array<string, mixed> $data @return array<string, mixed> */
    public function push(string $id, string $type, array $data, int $maxAttempts, int $delayMs = 0): array
    {
        $job = [
            'id' => $id,
            'type' => $type,
            'attempts' => 0,
            'maxAttempts' => $maxAttempts,
            'state' => JobState::Queued->value,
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

    /** Claims the next runnable job, or returns null when none is ready. */
    public function reserve(): ?Job
    {
        return $this->redisUrl() !== '' ? $this->redisReserve() : $this->fileReserve();
    }

    public function ack(Job $job, mixed $result = null): void
    {
        $row = $this->get($job->id);
        if ($row === null) {
            return;
        }
        $row['state'] = JobState::Succeeded->value;
        $row['result'] = $result;
        $row['updatedAt'] = Support::nowIso();
        $this->save($row);
    }

    public function fail(Job $job, string $error, bool $retry): void
    {
        $row = $this->get($job->id);
        if ($row === null) {
            return;
        }
        $attempts = (int) ($row['attempts'] ?? 0);
        if ($retry && $attempts < (int) $row['maxAttempts']) {
            $delay = (int) ($this->files->config['queue']['backoffBaseMs'] ?? 1000) * (2 ** max(0, $attempts - 1));
            $row['state'] = JobState::Queued->value;
            $row['runAfter'] = time() + (int) ceil($delay / 1000);
        } else {
            $row['state'] = JobState::Failed->value;
        }
        $row['error'] = $error;
        $row['updatedAt'] = Support::nowIso();
        $this->save($row);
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
        $job['state'] = JobState::Cancelled->value;
        $job['updatedAt'] = Support::nowIso();
        $this->save($job);
    }

    /**
     * Records live encoding or remote download progress so the HTTP process can
     * report percentage and ETA via SSE or polling while the worker runs.
     */
    public function recordProgress(
        string $fileId,
        ?float $ratio,
        int $startedAtMs,
        string $phase = 'processing',
        ?int $received = null,
        ?int $total = null,
    ): void {
        if ($fileId === '') {
            return;
        }
        $bounded = $ratio === null ? null : min(1.0, max(0.0, $ratio));
        $nowMs = (int) round(microtime(true) * 1000);
        $etaMs = $bounded !== null ? Estimate::remainingMs($startedAtMs, $bounded, $nowMs) : null;
        if ($this->redisUrl() !== '') {
            $key = 'filevora:progress:' . $fileId;
            $this->redis([
                'HSET',
                $key,
                'ratio',
                $bounded === null ? '' : (string) $bounded,
                'etaMs',
                $etaMs === null ? '' : (string) $etaMs,
                'phase',
                $phase,
                'received',
                $received === null ? '' : (string) $received,
                'total',
                $total === null ? '' : (string) $total,
            ]);
            $this->redis(['EXPIRE', $key, '3600']);

            return;
        }
        $dir = $this->progressDir();
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        $target = $dir . '/' . $this->safe($fileId) . '.json';
        $tmp = $target . '.' . bin2hex(random_bytes(4)) . '.tmp';
        $payload = Support::json([
            'ratio' => $bounded,
            'etaMs' => $etaMs,
            'phase' => $phase,
            'received' => $received,
            'total' => $total,
        ]);
        if (@file_put_contents($tmp, $payload) !== false) {
            @rename($tmp, $target);
        } else {
            @unlink($tmp);
        }
    }

    /**
     * @return array{ratio:?float,etaMs:?int,phase:?string,received:?int,total:?int}
     */
    public function readProgress(string $fileId): array
    {
        $empty = ['ratio' => null, 'etaMs' => null, 'phase' => null, 'received' => null, 'total' => null];
        if ($fileId === '') {
            return $empty;
        }
        if ($this->redisUrl() !== '') {
            try {
                $raw = $this->redis(['HGETALL', 'filevora:progress:' . $fileId]);
            } catch (\Throwable) {
                return $empty;
            }
            if (!is_array($raw) || $raw === []) {
                return $empty;
            }
            $map = [];
            $count = count($raw);
            for ($i = 0; $i + 1 < $count; $i += 2) {
                $map[(string) $raw[$i]] = (string) $raw[$i + 1];
            }

            return [
                'ratio' => isset($map['ratio']) && $map['ratio'] !== '' && is_numeric($map['ratio']) ? (float) $map['ratio'] : null,
                'etaMs' => isset($map['etaMs']) && $map['etaMs'] !== '' && is_numeric($map['etaMs']) ? (int) $map['etaMs'] : null,
                'phase' => isset($map['phase']) && $map['phase'] !== '' ? $map['phase'] : null,
                'received' => isset($map['received']) && $map['received'] !== '' && is_numeric($map['received']) ? (int) $map['received'] : null,
                'total' => isset($map['total']) && $map['total'] !== '' && is_numeric($map['total']) ? (int) $map['total'] : null,
            ];
        }
        $path = $this->progressDir() . '/' . $this->safe($fileId) . '.json';
        if (!is_file($path)) {
            return $empty;
        }
        $decoded = json_decode((string) @file_get_contents($path), true);
        if (!is_array($decoded)) {
            return $empty;
        }

        return [
            'ratio' => isset($decoded['ratio']) && is_numeric($decoded['ratio']) ? (float) $decoded['ratio'] : null,
            'etaMs' => isset($decoded['etaMs']) && is_numeric($decoded['etaMs']) ? (int) $decoded['etaMs'] : null,
            'phase' => isset($decoded['phase']) && is_string($decoded['phase']) ? $decoded['phase'] : null,
            'received' => isset($decoded['received']) && is_numeric($decoded['received']) ? (int) $decoded['received'] : null,
            'total' => isset($decoded['total']) && is_numeric($decoded['total']) ? (int) $decoded['total'] : null,
        ];
    }

    public function clearProgress(string $fileId): void
    {
        if ($fileId === '') {
            return;
        }
        if ($this->redisUrl() !== '') {
            try {
                $this->redis(['DEL', 'filevora:progress:' . $fileId]);
            } catch (\Throwable) {
                // Best-effort cleanup.
            }

            return;
        }
        @unlink($this->progressDir() . '/' . $this->safe($fileId) . '.json');
    }

    /** Tracks the active FFmpeg child PID for a job so cancelJob can stop it. */
    public function recordRunnerPid(string $jobId, ?int $pid): void
    {
        if ($jobId === '') {
            return;
        }
        if ($this->redisUrl() !== '') {
            try {
                $key = 'filevora:runner:' . $jobId;
                if ($pid === null || $pid <= 0) {
                    $this->redis(['DEL', $key]);
                } else {
                    $this->redis(['SET', $key, (string) $pid, 'EX', '3600']);
                }
            } catch (\Throwable) {
                // Worker telemetry is best-effort.
            }

            return;
        }
        $dir = $this->runnerDir();
        $path = $dir . '/' . $this->safe($jobId) . '.pid';
        if ($pid === null || $pid <= 0) {
            @unlink($path);

            return;
        }
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        @file_put_contents($path, (string) $pid);
    }

    public function readRunnerPid(string $jobId): ?int
    {
        if ($jobId === '') {
            return null;
        }
        if ($this->redisUrl() !== '') {
            try {
                $raw = $this->redis(['GET', 'filevora:runner:' . $jobId]);
            } catch (\Throwable) {
                return null;
            }
            $pid = is_string($raw) && ctype_digit($raw) ? (int) $raw : 0;

            return $pid > 0 ? $pid : null;
        }
        $path = $this->runnerDir() . '/' . $this->safe($jobId) . '.pid';
        if (!is_file($path)) {
            return null;
        }
        $raw = trim((string) @file_get_contents($path));

        return $raw !== '' && ctype_digit($raw) && (int) $raw > 0 ? (int) $raw : null;
    }

    /** @param array<string, mixed> $job */
    private function save(array $job): void
    {
        if ($this->redisUrl() !== '') {
            $this->redis(['SET', $this->redisKey((string) $job['id']), Support::json($job)]);
            if (($job['state'] ?? '') === JobState::Queued->value) {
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

    /**
     * Each candidate file is locked while it is read and rewritten, so two
     * filesystem workers cannot claim the same job.
     */
    private function fileReserve(): ?Job
    {
        $dir = $this->dir();
        if (!is_dir($dir)) {
            return null;
        }
        foreach (glob($dir . '/*.json') ?: [] as $path) {
            $fh = @fopen($path, 'c+b');
            if ($fh === false) {
                continue;
            }
            if (!flock($fh, LOCK_EX)) {
                fclose($fh);

                continue;
            }
            $job = json_decode((string) stream_get_contents($fh), true);
            if (!is_array($job) || ($job['state'] ?? '') !== JobState::Queued->value || ($job['runAfter'] ?? 0) > time()) {
                flock($fh, LOCK_UN);
                fclose($fh);

                continue;
            }
            $job['state'] = JobState::Processing->value;
            $job['attempts'] = (int) ($job['attempts'] ?? 0) + 1;
            $job['updatedAt'] = Support::nowIso();
            rewind($fh);
            ftruncate($fh, 0);
            fwrite($fh, Support::json($job));
            fflush($fh);
            flock($fh, LOCK_UN);
            fclose($fh);

            return Job::fromRow($job);
        }

        return null;
    }

    private function redisReserve(): ?Job
    {
        $id = $this->redis(['RPOP', $this->redisList()]);
        if (!is_string($id) || $id === '') {
            return null;
        }
        $job = $this->get($id);
        if ($job === null || ($job['state'] ?? '') === JobState::Cancelled->value) {
            return null;
        }
        if (($job['runAfter'] ?? 0) > time()) {
            $this->redis(['LPUSH', $this->redisList(), $id]);

            return null;
        }
        $job['state'] = JobState::Processing->value;
        $job['attempts'] = (int) ($job['attempts'] ?? 0) + 1;
        $job['updatedAt'] = Support::nowIso();
        $this->redis(['SET', $this->redisKey($id), Support::json($job)]);

        return Job::fromRow($job);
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
        return $this->files->storageRoot() . '/.filevora/jobs';
    }

    private function progressDir(): string
    {
        return $this->files->storageRoot() . '/.filevora/progress';
    }

    private function runnerDir(): string
    {
        return $this->files->storageRoot() . '/.filevora/runners';
    }

    private function safe(string $id): string
    {
        return preg_replace('/[^a-zA-Z0-9_-]/', '_', $id) ?? 'job';
    }

    /**
     * Sends one command on a fresh connection. AUTH and SELECT run first when
     * the URL carries credentials or a database number.
     *
     * @param list<string> $args
     */
    private function redis(array $args): mixed
    {
        $url = parse_url($this->redisUrl());
        if ($url === false || empty($url['host'])) {
            throw \Filevora\fail('STORAGE_UNAVAILABLE', ['message' => 'REDIS_URL is not a valid URL.']);
        }
        $socket = @fsockopen((string) $url['host'], (int) ($url['port'] ?? 6379), $errno, $err, 2.0);
        if ($socket === false) {
            throw \Filevora\fail('STORAGE_UNAVAILABLE', ['message' => 'Redis is unavailable.', 'context' => ['errno' => $errno]]);
        }
        stream_set_timeout($socket, 2);
        try {
            if (isset($url['pass'])) {
                $auth = isset($url['user']) && $url['user'] !== '' ? ['AUTH', (string) $url['user'], (string) $url['pass']] : ['AUTH', (string) $url['pass']];
                $this->exchange($socket, $auth);
            }
            $database = trim((string) ($url['path'] ?? ''), '/');
            if ($database !== '' && ctype_digit($database)) {
                $this->exchange($socket, ['SELECT', $database]);
            }

            return $this->exchange($socket, $args);
        } finally {
            fclose($socket);
        }
    }

    /**
     * @param resource $socket
     * @param list<string> $args
     */
    private function exchange($socket, array $args): mixed
    {
        $payload = '*' . count($args) . "\r\n";
        foreach ($args as $arg) {
            $payload .= '$' . strlen($arg) . "\r\n" . $arg . "\r\n";
        }
        fwrite($socket, $payload);

        return $this->readResp($socket);
    }

    /** @param resource $socket */
    private function readResp($socket): mixed
    {
        $line = fgets($socket);
        if ($line === false) {
            throw \Filevora\fail('STORAGE_UNAVAILABLE', ['message' => 'Redis closed the connection.']);
        }
        $line = rtrim($line, "\r\n");
        $prefix = $line[0] ?? '';
        $rest = substr($line, 1);

        return match ($prefix) {
            '+' => $rest,
            '-' => throw \Filevora\fail('STORAGE_UNAVAILABLE', ['message' => 'Redis returned an error.']),
            ':' => (int) $rest,
            '$' => $rest === '-1' ? null : $this->readBulk($socket, (int) $rest),
            '*' => (int) $rest < 0 ? null : $this->readArray($socket, (int) $rest),
            default => $rest,
        };
    }

    /**
     * @param resource $socket
     * @return list<mixed>
     */
    private function readArray($socket, int $count): array
    {
        $items = [];
        for ($i = 0; $i < $count; $i++) {
            $items[] = $this->readResp($socket);
        }

        return $items;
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
