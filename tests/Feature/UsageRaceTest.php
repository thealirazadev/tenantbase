<?php

use App\Models\Tenant;
use Illuminate\Support\Facades\DB;
use PgSql\Connection;
use TenantBase\Tenancy\Exceptions\PlanLimitExceeded;
use TenantBase\Tenancy\Tenancy;
use TenantBase\Tenancy\UsageMeter;

/**
 * Two real connections compete for the last slot, so this test commits rows
 * outside the RefreshDatabase transaction and removes them again at the end.
 */
function raceConnection(): Connection
{
    $config = config('database.connections.pgsql');

    return pg_connect(sprintf(
        "host='%s' port='%s' dbname='%s' user='%s' password='%s'",
        $config['host'], $config['port'], $config['database'], $config['username'], $config['password'],
    ), PGSQL_CONNECT_FORCE_NEW);
}

/**
 * The guarded statement exactly as UsageMeter issues it, captured without
 * running it. Pretend mode inlines the (trusted, numeric) bindings.
 */
function guardedIncrement(Tenant $tenant): string
{
    $queries = DB::pretend(function () use ($tenant): void {
        try {
            app(Tenancy::class)->runAs($tenant, fn () => app(UsageMeter::class)->increment('projects'));
        } catch (PlanLimitExceeded) {
            // Pretended statements affect no rows; only the SQL matters here.
        }
    });

    return collect($queries)
        ->pluck('query')
        ->first(fn (string $query): bool => str_starts_with($query, 'update "usage_counters"'));
}

it('lets exactly one of two concurrent creators take the last slot', function (): void {
    $setup = raceConnection();
    $tenantId = (int) pg_fetch_result(pg_query_params(
        $setup,
        "insert into tenants (name, slug, plan, created_at, updated_at) values ($1, $2, 'free', now(), now()) returning id",
        ['Race Inc', 'race-'.bin2hex(random_bytes(4))],
    ), 0, 0);

    try {
        pg_query($setup, 'begin');
        pg_query_params($setup, "select set_config('app.tenant_id', $1, true)", [(string) $tenantId]);
        pg_query_params($setup, "insert into usage_counters (tenant_id, resource, value) values ($1, 'projects', 2)", [$tenantId]);
        pg_query($setup, 'commit');

        $sql = guardedIncrement(Tenant::findOrFail($tenantId));
        expect($sql)->toContain('"value" < 3');

        $first = raceConnection();
        $second = raceConnection();

        foreach ([$first, $second] as $connection) {
            pg_query($connection, 'begin');
            pg_query_params($connection, "select set_config('app.tenant_id', $1, true)", [(string) $tenantId]);
        }

        // The first creator takes the last slot and holds the row lock.
        expect(pg_affected_rows(pg_query($first, $sql)))->toBe(1);

        // The second one queues on that lock...
        pg_send_query($second, $sql);
        usleep(200_000);
        expect(pg_connection_busy($second))->toBeTrue();

        // ...and, once the first commits, re-checks the guard and finds no room.
        pg_query($first, 'commit');
        expect(pg_affected_rows(pg_get_result($second)))->toBe(0);
        pg_query($second, 'commit');

        pg_query($setup, 'begin');
        pg_query_params($setup, "select set_config('app.tenant_id', $1, true)", [(string) $tenantId]);
        $final = (int) pg_fetch_result(pg_query_params(
            $setup,
            "select value from usage_counters where tenant_id = $1 and resource = 'projects'",
            [$tenantId],
        ), 0, 0);
        pg_query($setup, 'commit');

        expect($final)->toBe(3);
    } finally {
        // The cascade removes the counter row along with the landlord row.
        pg_query_params($setup, 'delete from tenants where id = $1', [$tenantId]);
    }
});
