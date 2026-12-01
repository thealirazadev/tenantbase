<?php

namespace TenantBase\Tenancy\Jobs;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Queue;
use Illuminate\Support\Facades\Log;
use LogicException;
use TenantBase\Tenancy\Exceptions\MissingTenantContext;
use TenantBase\Tenancy\Tenancy;

/**
 * The queue half of tenant context. On push it stamps every TenantAware job
 * with the active tenant, so the caller can never pick the tenant and a job
 * dispatched with no context fails at dispatch time rather than in the
 * worker. In the worker it drops any context a previous job left behind, and
 * remembers which tenant the job being processed belongs to so the next job
 * of a chain, which Laravel dispatches after the job's middleware has
 * finished, is stamped with the same tenant.
 */
class QueueTenancy
{
    /** @var array<string, int> tenant id of each job this process is running, by job id */
    private array $processing = [];

    private bool $registered = false;

    public function __construct(private readonly Tenancy $tenancy) {}

    public function register(Dispatcher $events): void
    {
        if ($this->registered) {
            return;
        }

        $this->registered = true;

        Queue::createPayloadUsing(fn (?string $connection, ?string $queue, array $payload): array => $this->stamp($payload));

        $events->listen(JobProcessing::class, fn (JobProcessing $event) => $this->starting($event->connectionName, $event->job));
        $events->listen(JobProcessed::class, fn (JobProcessed $event) => $this->finished($event->job));
        $events->listen(JobExceptionOccurred::class, fn (JobExceptionOccurred $event) => $this->finished($event->job));
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function stamp(array $payload): array
    {
        $command = $payload['data']['command'] ?? null;

        if (! is_object($command) || ! in_array(TenantAware::class, class_uses_recursive($command), true)) {
            return [];
        }

        $this->assertRestoresContext($command);

        $tenantId = $this->tenancy->id() ?? $this->processingTenantId()
            ?? throw MissingTenantContext::forQuery('queued job '.$command::class);

        // The context decides, not the caller: a job pre-filled with another
        // tenant's id would otherwise be a write path into that tenant.
        if ($command->tenantId !== null && $command->tenantId !== $tenantId) {
            throw new LogicException(sprintf(
                'Job [%s] names tenant [%d] but was dispatched in tenant [%d].',
                $command::class,
                $command->tenantId,
                $tenantId,
            ));
        }

        $command->tenantId = $tenantId;

        return ['tenant_id' => $tenantId];
    }

    public function starting(string $connection, Job $job): void
    {
        // A worker runs each job from a clean slate. The sync driver runs
        // jobs inside the dispatcher's own request or command, whose context
        // is legitimate and must be left alone.
        if ($connection !== 'sync' && $this->tenancy->hasContext()) {
            Log::warning('tenancy.context_leaked', [
                'tenant_id' => $this->tenancy->id(),
                'next_job' => $job->resolveName(),
            ]);

            $this->tenancy->deactivate();
        }

        if ($connection !== 'sync') {
            $this->processing = [];
        }

        $tenantId = $job->payload()['tenant_id'] ?? null;

        if (is_int($tenantId) && $job->uuid() !== null) {
            $this->processing[$job->uuid()] = $tenantId;
        }
    }

    public function finished(Job $job): void
    {
        if ($job->uuid() !== null) {
            unset($this->processing[$job->uuid()]);
        }
    }

    private function processingTenantId(): ?int
    {
        return $this->processing === [] ? null : end($this->processing);
    }

    /**
     * A job that overrides middleware() and drops RestoreTenantContext would
     * run with no context at all; refuse it while the caller is still there.
     */
    private function assertRestoresContext(object $command): void
    {
        $middleware = array_merge(
            method_exists($command, 'middleware') ? $command->middleware() : [],
            $command->middleware ?? [],
        );

        foreach ($middleware as $entry) {
            if ($entry instanceof RestoreTenantContext) {
                return;
            }
        }

        throw new LogicException(sprintf(
            'Tenant-aware job [%s] must include %s in its middleware.',
            $command::class,
            RestoreTenantContext::class,
        ));
    }
}
