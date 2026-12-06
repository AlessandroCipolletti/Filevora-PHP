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
 * Jobs are a Redis list `filevora:queue:wait` with documents at
 * `filevora:job:{id}`. Progress is `filevora:progress:{fileId}` and runner
 * PIDs are `filevora:runner:{jobId}`. The driver string in config is `bullmq`.
 * This client does not use a BullMQ key layout.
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
        $raw = $this->redis(['GET', $this->redisKey($id)]);
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        $job = json_decode($raw, true);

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

    public function clearProgress(string $fileId): void
    {
        if ($fileId === '') {
            return;
        }
        try {
            $this->redis(['DEL', 'filevora:progress:' . $fileId]);
        } catch (\Throwable) {
            // Best-effort cleanup.
        }
    }

    /** Tracks the active FFmpeg child PID for a job so cancelJob can stop it. */
    public function recordRunnerPid(string $jobId, ?int $pid): void
    {
        if ($jobId === '') {
            return;
        }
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
    }

    public function readRunnerPid(string $jobId): ?int
    {
        if ($jobId === '') {
            return null;
        }
        try {
            $raw = $this->redis(['GET', 'filevora:runner:' . $jobId]);
        } catch (\Throwable) {
            return null;
        }
        $pid = is_string($raw) && ctype_digit($raw) ? (int) $raw : 0;

        return $pid > 0 ? $pid : null;
    }

    /** @param array<string, mixed> $job */
    private function save(array $job): void
    {
        $this->redis(['SET', $this->redisKey((string) $job['id']), Support::json($job)]);
        if (($job['state'] ?? '') === JobState::Queued->value) {
            $this->redis(['LPUSH', $this->redisList(), (string) $job['id']]);
        }
    }

    private function redisUrl(): string
    {
        $url = (string) ($this->files->config['queue']['redisUrl'] ?? '');
        if ($url === '') {
            throw \Filevora\fail('INVALID_CONFIG', [
                'message' => 'REDIS_URL is required. Filevora runs processing jobs on Redis. Start php bin/filevora worker as a separate process.',
            ]);
        }

        return $url;
    }

    private function redisList(): string
    {
        return 'filevora:queue:wait';
    }

    private function redisKey(string $id): string
    {
        return 'filevora:job:' . $id;
    }

    /**
     * Sends one command on a fresh connection. AUTH and SELECT run first when
     * the URL carries credentials or a database number.
     *
     * @param list<string> $args
     */
    private function redis(array $args): mixed
    {
        return Resp::command($this->redisUrl(), $args);
    }
}
