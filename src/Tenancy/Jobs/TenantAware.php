<?php

namespace TenantBase\Tenancy\Jobs;

/**
 * Marks a queued job as tenant data work. The tenant is captured from the
 * active context when the job is pushed (see QueueTenancy), never passed in by
 * the caller, and RestoreTenantContext re-activates it in the worker.
 *
 * A job that declares its own middleware() must keep RestoreTenantContext in
 * the list; pushing one without it throws instead of running unscoped.
 */
trait TenantAware
{
    /** Stamped from the active context at push time; never set it by hand. */
    public ?int $tenantId = null;

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [new RestoreTenantContext];
    }
}
