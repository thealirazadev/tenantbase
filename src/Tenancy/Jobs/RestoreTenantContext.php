<?php

namespace TenantBase\Tenancy\Jobs;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use TenantBase\Tenancy\Exceptions\TenantJobOrphaned;
use TenantBase\Tenancy\Tenancy;

/**
 * Job middleware that runs a TenantAware job inside its tenant's context: the
 * tenant is re-read and re-checked in the worker, then the job runs through
 * Tenancy::runAs(), so it gets its own transaction, the same two nets as an
 * HTTP request, and the previous context back afterwards.
 */
class RestoreTenantContext
{
    public function handle(object $job, Closure $next): mixed
    {
        $tenantId = $job->tenantId ?? null;

        if (! is_int($tenantId)) {
            return $this->orphan($job, TenantJobOrphaned::missingTenantId($job::class), null);
        }

        $tenant = $this->tenantModel()->newQuery()->find($tenantId);

        if ($tenant === null) {
            return $this->orphan($job, TenantJobOrphaned::tenantMissing($job::class, $tenantId), $tenantId);
        }

        if ($tenant->isSuspended()) {
            return $this->orphan($job, TenantJobOrphaned::tenantSuspended($job::class, $tenantId), $tenantId);
        }

        return app(Tenancy::class)->runAs($tenant, fn (): mixed => $next($job));
    }

    /**
     * Fail permanently rather than retry: a deleted or suspended tenant will
     * not come back between attempts, so retries are only noise.
     */
    private function orphan(object $job, TenantJobOrphaned $reason, ?int $tenantId): null
    {
        Log::warning('tenancy.job_orphaned', [
            'job' => $job::class,
            'tenant_id' => $tenantId,
            'reason' => $reason->getMessage(),
        ]);

        if (property_exists($job, 'job') && $job->job !== null && method_exists($job, 'fail')) {
            $job->fail($reason);

            return null;
        }

        throw $reason;
    }

    private function tenantModel(): Model
    {
        /** @var class-string<Model> $class */
        $class = config('tenantbase.models.tenant');

        return new $class;
    }
}
