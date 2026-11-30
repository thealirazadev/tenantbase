<?php

namespace TenantBase\Tenancy\Exceptions;

use RuntimeException;

/**
 * A tenant job whose tenant is gone or suspended. Jobs fail with this
 * permanently: retrying cannot bring the tenant back.
 */
class TenantJobOrphaned extends RuntimeException
{
    public static function missingTenantId(string $job): self
    {
        return new self("Job [{$job}] carries no tenant id.");
    }

    public static function tenantMissing(string $job, int $tenantId): self
    {
        return new self("Job [{$job}] belongs to tenant [{$tenantId}], which no longer exists.");
    }

    public static function tenantSuspended(string $job, int $tenantId): self
    {
        return new self("Job [{$job}] belongs to tenant [{$tenantId}], which is suspended.");
    }
}
