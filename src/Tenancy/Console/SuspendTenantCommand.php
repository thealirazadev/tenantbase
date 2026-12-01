<?php

namespace TenantBase\Tenancy\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use TenantBase\Tenancy\Console\Concerns\FindsTenant;

/**
 * Suspension blocks every request to the workspace (403 tenant_suspended)
 * and leaves its data untouched. Suspending twice keeps the first timestamp.
 */
class SuspendTenantCommand extends Command
{
    use FindsTenant;

    protected $signature = 'tenant:suspend
        {tenant : Slug or id of the tenant}';

    protected $description = 'Suspend a tenant: its workspace stops serving requests';

    public function handle(): int
    {
        $tenant = $this->findTenant((string) $this->argument('tenant'));

        if ($tenant === null) {
            return $this->reportFailure("No tenant matches [{$this->argument('tenant')}].");
        }

        // One guarded statement, so a concurrent suspend cannot overwrite the
        // original suspension time.
        $changed = $tenant->newQuery()
            ->whereKey($tenant->getKey())
            ->whereNull('suspended_at')
            ->update(['suspended_at' => $tenant->freshTimestamp()]);

        $tenant->refresh();

        if ($changed === 0) {
            $this->line(sprintf(
                'Tenant %s was already suspended at %s.',
                $this->describeTenant($tenant),
                $tenant->getAttribute('suspended_at')?->toIso8601String(),
            ));

            return self::SUCCESS;
        }

        Log::info('tenant.suspended', ['tenant_id' => $tenant->getKey(), 'slug' => $tenant->getAttribute('slug')]);

        $this->line(sprintf(
            'Tenant %s suspended at %s.',
            $this->describeTenant($tenant),
            $tenant->getAttribute('suspended_at')?->toIso8601String(),
        ));

        return self::SUCCESS;
    }
}
