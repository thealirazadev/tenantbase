<?php

namespace TenantBase\Tenancy\Queue;

use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Queue\SyncQueue;
use Throwable;

/**
 * The deferred and background drivers run a job after the response, in this
 * process or a child one. Laravel's own versions build the job payload only
 * then, which breaks tenant jobs twice over:
 *
 * - QueueTenancy stamps a TenantAware job with the tenant while the payload
 *   is built, and by then the request's tenant context is gone, so the job
 *   fails with MissingTenantContext instead of running.
 * - The push happens after the request transaction has ended, so it cannot
 *   wait for the commit. A request that rolled back with a sub-400 response
 *   (a validation redirect) still ran its jobs for work that never happened.
 *
 * These queues build the payload at dispatch, inside the dispatching context,
 * and hand it over only once the surrounding transaction commits (after_commit
 * in config/queue.php); a rollback discards it.
 *
 * @mixin SyncQueue
 */
trait RunsPrebuiltPayloads
{
    public function push($job, $data = '', $queue = null)
    {
        $payload = $this->createPayload($job, $queue, $data);
        $handOver = fn () => $this->runLater($payload, $queue);

        if ($this->shouldDispatchAfterCommit($job) && $this->container->bound('db.transactions')) {
            if ($job instanceof ShouldBeUnique) {
                $this->container->make('db.transactions')->addCallbackForRollback(
                    fn () => (new UniqueLock($this->container->make(Cache::class)))->release($job)
                );
            }

            return $this->container->make('db.transactions')->addCallback($handOver);
        }

        return $handOver();
    }

    /**
     * Schedules the payload to run after the response.
     */
    abstract protected function runLater(string $payload, ?string $queue): mixed;

    /**
     * Runs a payload built earlier, exactly as the sync driver runs a fresh one.
     */
    public function runPayload(string $payload, ?string $queue): int
    {
        $queueJob = $this->resolveJob($payload, $queue);

        try {
            $this->raiseBeforeJobEvent($queueJob);

            $queueJob->fire();

            $this->raiseAfterJobEvent($queueJob);
        } catch (Throwable $e) {
            $exceptionOccurred = true;

            $this->handleException($queueJob, $e);
        } finally {
            $this->raiseJobAttemptedEvent($queueJob, $exceptionOccurred ?? false);
        }

        return 0;
    }
}
