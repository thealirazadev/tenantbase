<?php

namespace TenantBase\Tenancy\Exceptions;

use LogicException;

/**
 * Thrown when code inside withoutTenancy() tries to write to, or lock rows of,
 * a tenant-owned table. The bypass is read-only for tenant data; the database
 * would quietly confine such a statement to the active tenant (or to nothing),
 * which hides the mistake instead of reporting it.
 */
class BypassWriteRefused extends LogicException
{
    public static function for(string $action, string $table): self
    {
        return new self(
            "withoutTenancy() is read-only for tenant data: refused to {$action} [{$table}]. ".
            'Write through Tenancy::runAs($tenant, ...) instead.'
        );
    }
}
