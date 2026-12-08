<?php

namespace TenantBase\Tenancy\Queue;

use Illuminate\Queue\BackgroundQueue;
use Illuminate\Support\Facades\Concurrency;

/**
 * The `background` driver: runs the job in a child PHP process started after
 * the response. The child receives the payload built at dispatch, so it needs
 * no tenant context of its own; RestoreTenantContext activates the stamped
 * tenant there. See RunsPrebuiltPayloads.
 */
class TenantBackgroundQueue extends BackgroundQueue
{
    use RunsPrebuiltPayloads;

    protected function runLater(string $payload, ?string $queue): mixed
    {
        $connection = $this->getConnectionName();

        Concurrency::driver('process')->defer(
            static fn () => TenantBackgroundQueue::runInChild($payload, $queue, $connection)
        );

        return null;
    }

    /**
     * Entry point inside the child process.
     */
    public static function runInChild(string $payload, ?string $queue, string $connection): int
    {
        $runner = new self;
        $runner->setContainer(app());
        $runner->setConnectionName($connection);

        return $runner->runPayload($payload, $queue);
    }
}
