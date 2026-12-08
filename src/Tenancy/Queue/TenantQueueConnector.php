<?php

namespace TenantBase\Tenancy\Queue;

use Illuminate\Contracts\Queue\Queue;
use Illuminate\Queue\Connectors\ConnectorInterface;

/**
 * Connects the `deferred` and `background` drivers to their tenant-safe
 * queues, keeping the connection's after_commit setting.
 */
class TenantQueueConnector implements ConnectorInterface
{
    /**
     * @param  class-string<TenantDeferredQueue|TenantBackgroundQueue>  $queue
     */
    public function __construct(private readonly string $queue) {}

    /**
     * @param  array<string, mixed>  $config
     */
    public function connect(array $config): Queue
    {
        return new ($this->queue)($config['after_commit'] ?? null);
    }
}
