<?php

namespace TenantBase\Tenancy;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use TenantBase\Tenancy\Exceptions\MissingTenantContext;
use TenantBase\Tenancy\Exceptions\PlanLimitExceeded;

/**
 * Live plan gauges (projects, members). Every change is one guarded UPDATE on
 * the tenant's counter row: the row lock serializes concurrent writers, so two
 * requests can never both take the last slot.
 *
 * The counter change shares the caller's transaction. Callers that catch an
 * exception and carry on (a controller turning it into a redirect) must wrap
 * the increment and the write it guards in DB::transaction(), so a failed
 * write also undoes its increment.
 *
 * Lock order: the counter row first, then the rows it pays for. A create takes
 * the counter in increment() before it inserts; a delete must call lock()
 * before it locks or deletes its row. Taken the other way round, a delete and
 * a create with the same unique name each wait for the other: the create's
 * insert waits on the deleted row, the delete's decrement on the counter.
 */
class UsageMeter
{
    private const TABLE = 'usage_counters';

    public function __construct(private readonly Tenancy $tenancy) {}

    /**
     * Take one unit of a gauge, or throw when the plan has no room left.
     *
     * @throws PlanLimitExceeded
     */
    public function increment(string $resource): void
    {
        $tenantId = $this->tenantId();
        $limit = $this->limit($resource);

        $affected = DB::table(self::TABLE)
            ->where('tenant_id', $tenantId)
            ->where('resource', $resource)
            ->when($limit !== null, fn ($query) => $query->where('value', '<', $limit))
            ->increment('value');

        if ($affected === 1) {
            return;
        }

        if (! $this->counterExists($tenantId, $resource)) {
            Log::error('usage.counter_missing', ['tenant_id' => $tenantId, 'resource' => $resource]);
        }

        throw new PlanLimitExceeded($resource, $limit);
    }

    /**
     * Lock a gauge's counter row for the rest of the transaction, so a delete
     * queues behind (or ahead of) concurrent creates before it touches the row
     * it is about to remove. See the lock order in the class comment.
     */
    public function lock(string $resource): void
    {
        DB::table(self::TABLE)
            ->where('tenant_id', $this->tenantId())
            ->where('resource', $resource)
            ->lockForUpdate()
            ->value('value');
    }

    /**
     * Give one unit back. Never goes below zero; a counter already at zero
     * means it drifted, which is logged rather than raised.
     */
    public function decrement(string $resource): void
    {
        $tenantId = $this->tenantId();

        $affected = DB::table(self::TABLE)
            ->where('tenant_id', $tenantId)
            ->where('resource', $resource)
            ->where('value', '>', 0)
            ->decrement('value');

        if ($affected === 0) {
            Log::warning('usage.counter_drift', ['tenant_id' => $tenantId, 'resource' => $resource]);
        }
    }

    public function used(string $resource): int
    {
        return (int) DB::table(self::TABLE)
            ->where('tenant_id', $this->tenantId())
            ->where('resource', $resource)
            ->value('value');
    }

    /**
     * The active tenant's limit for a gauge; null means unlimited. A plan that
     * is no longer configured falls back to the default plan's limits.
     */
    public function limit(string $resource): ?int
    {
        $plan = (string) $this->tenancy->tenant()?->getAttribute('plan');
        $plans = (array) config('plans.plans');

        if (! array_key_exists($plan, $plans)) {
            Log::warning('usage.unknown_plan', ['tenant_id' => $this->tenancy->id(), 'plan' => $plan]);
            $plan = (string) config('plans.default');
        }

        $limit = $plans[$plan]['limits'][$resource] ?? null;

        return $limit === null ? null : (int) $limit;
    }

    /**
     * Seed the counters of a freshly provisioned tenant. Runs in its context.
     *
     * @param  array<string, int>  $values
     */
    public function seed(array $values): void
    {
        $tenantId = $this->tenantId();

        DB::table(self::TABLE)->insert(array_map(
            fn (string $resource, int $value): array => ['tenant_id' => $tenantId, 'resource' => $resource, 'value' => $value],
            array_keys($values),
            array_values($values),
        ));
    }

    private function counterExists(int $tenantId, string $resource): bool
    {
        return DB::table(self::TABLE)->where('tenant_id', $tenantId)->where('resource', $resource)->exists();
    }

    /**
     * Metering needs a real tenant context: a withoutTenancy() bypass is
     * read-only by design and carries no tenant to charge.
     */
    private function tenantId(): int
    {
        return $this->tenancy->id() ?? throw MissingTenantContext::forQuery(self::TABLE);
    }
}
