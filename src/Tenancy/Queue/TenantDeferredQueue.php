<?php

namespace TenantBase\Tenancy\Queue;

use Illuminate\Queue\DeferredQueue;

use function Illuminate\Support\defer;

/**
 * The `deferred` driver: runs the job in this process once the response has
 * been sent. See RunsPrebuiltPayloads for why the payload is built early.
 */
class TenantDeferredQueue extends DeferredQueue
{
    use RunsPrebuiltPayloads;

    protected function runLater(string $payload, ?string $queue): mixed
    {
        defer(fn () => $this->runPayload($payload, $queue));

        return null;
    }
}
