<?php

namespace TenantBase\Tenancy\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use TenantBase\Tenancy\Console\Concerns\FindsTenant;

class UnsuspendTenantCommand extends Command
{
    use FindsTenant;

    protected $signature = 'tenant:unsuspend
        {tenant : Slug or id of the tenant}';

    protected $description = 'Lift a tenant suspension so its workspace serves requests again';

    public function handle(): int
    {
        $tenant = $this->findTenant((string) $this->argument('tenant'));

        if ($tenant === null) {
            return $this->reportFailure("No tenant matches [{$this->argument('tenant')}].");
        }

        $changed = $tenant->newQuery()
            ->whereKey($tenant->getKey())
            ->whereNotNull('suspended_at')
            ->update(['suspended_at' => null]);

        if ($changed === 0) {
            $this->line(sprintf('Tenant %s is not suspended.', $this->describeTenant($tenant)));

            return self::SUCCESS;
        }

        Log::info('tenant.unsuspended', ['tenant_id' => $tenant->getKey(), 'slug' => $tenant->getAttribute('slug')]);

        $this->line(sprintf('Tenant %s is active again.', $this->describeTenant($tenant)));

        return self::SUCCESS;
    }
}
