<?php

declare(strict_types=1);

namespace Filevora\Worker;

use Filevora\Errors\FileSdkError;
use Filevora\Server\FileService;
use Filevora\Support;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Drains the processing queue. Used by `php bin/filevora worker` and by tests.
 *
 * - run(once: true) returns when the queue has no ready job.
 * - run(maxJobs: N) returns after N jobs.
 * - run(maxIdleMs: M) exits after M continuous milliseconds with an empty queue.
 * - SIGTERM and SIGINT (pcntl) stop the loop after the current job finishes.
 *   A running job is never interrupted. processing.shutdownGraceMs is not enforced.
 */
final class Worker
{
    private bool $stopping = false;

    public function __construct(
        private FileService $files,
        private LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /** @return array{processed:int,succeeded:int,failed:int,stopped:bool} */
    public function run(?int $maxJobs = null, bool $once = false, int $idleMs = 200, ?int $maxIdleMs = null): array
    {
        $this->installSignalHandlers();
        $queue = $this->files->queue();
        $pipeline = $this->files->pipeline();
        $stats = ['processed' => 0, 'succeeded' => 0, 'failed' => 0, 'stopped' => false];
        $idleStartedMs = null;
        $lastHeartbeat = 0;
        while (!$this->stopping) {
            $now = time();
            if ($now - $lastHeartbeat >= 5) {
                $this->heartbeatLease();
                $lastHeartbeat = $now;
            }
            if ($maxJobs !== null && $stats['processed'] >= $maxJobs) {
                break;
            }
            $job = $queue->reserve();
            if ($job === null) {
                if ($once) {
                    break;
                }
                $nowMs = (int) round(microtime(true) * 1000);
                $idleStartedMs ??= $nowMs;
                if ($maxIdleMs !== null && ($nowMs - $idleStartedMs) >= $maxIdleMs) {
                    break;
                }
                $this->idle($idleMs);

                continue;
            }
            $idleStartedMs = null;
            $stats['processed']++;
            try {
                $result = $pipeline->run($job);
                $queue->ack($job, $result);
                $stats['succeeded']++;
                $this->logger->info('job.succeeded', ['jobId' => $job->id, 'type' => $job->type]);
            } catch (FileSdkError $error) {
                $queue->fail($job, $error->code . ': ' . $error->getMessage(), $error->retryable);
                $stats['failed']++;
                $this->logger->warning('job.failed', ['jobId' => $job->id, 'type' => $job->type, 'code' => $error->code, 'retryable' => $error->retryable]);
            } catch (\Throwable $error) {
                $queue->fail($job, $error->getMessage(), false);
                $stats['failed']++;
                $this->logger->error('job.crashed', ['jobId' => $job->id, 'type' => $error::class, 'jobType' => $job->type]);
            }
        }
        $stats['stopped'] = $this->stopping;

        return $stats;
    }

    /** Asks the loop to stop after the current job. */
    public function requestStop(): void
    {
        $this->stopping = true;
    }

    private function heartbeatLease(): void
    {
        $leasePath = $this->files->storageRoot() . '/.filevora/worker-lease.json';
        if (!is_file($leasePath)) {
            return;
        }
        $lease = json_decode((string) @file_get_contents($leasePath), true);
        $myPid = function_exists('getmypid') ? (int) getmypid() : 0;
        if (!is_array($lease) || $myPid <= 0 || (int) ($lease['pid'] ?? 0) !== $myPid) {
            return;
        }
        $leaseSeconds = max(10, (int) ($this->files->config['queue']['leaseSeconds'] ?? 120));
        $lease['heartbeat_at'] = Support::nowIso();
        $lease['expires_at'] = gmdate('Y-m-d\TH:i:s.000\Z', time() + $leaseSeconds);
        @file_put_contents($leasePath, Support::json($lease));
    }

    private function installSignalHandlers(): void
    {
        if (!function_exists('pcntl_signal') || !function_exists('pcntl_async_signals')) {
            return;
        }
        pcntl_async_signals(true);
        $stop = function (): void {
            $this->stopping = true;
        };
        pcntl_signal(SIGTERM, $stop);
        pcntl_signal(SIGINT, $stop);
    }

    /** Sleeps in short slices so a stop signal is noticed quickly. */
    private function idle(int $ms): void
    {
        $remaining = max(0, $ms);
        while ($remaining > 0 && !$this->stopping) {
            $slice = min(50, $remaining);
            usleep($slice * 1000);
            $remaining -= $slice;
        }
    }
}
