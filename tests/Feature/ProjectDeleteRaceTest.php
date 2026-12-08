<?php

use App\Models\User;
use Illuminate\Support\Facades\DB;
use PgSql\Connection;

/**
 * A project is deleted while another request creates one with the same name.
 * The delete runs through the real controller; the create is the two
 * statements ProjectController::store() issues (the guarded gauge increment,
 * then the insert), sent on a second connection at the worst moment: after the
 * delete has removed the row and before it gives the slot back.
 *
 * Both requests must commit for real, so this test leaves the RefreshDatabase
 * transaction and removes its rows itself, like UsageRaceTest.
 */
function deleteRaceConnection(): Connection
{
    $config = config('database.connections.pgsql');

    return pg_connect(sprintf(
        "host='%s' port='%s' dbname='%s' user='%s' password='%s'",
        $config['host'], $config['port'], $config['database'], $config['username'], $config['password'],
    ), PGSQL_CONNECT_FORCE_NEW);
}

/**
 * @param  array<int, mixed>  $params
 */
function deleteRaceValue(Connection $connection, string $sql, array $params = []): mixed
{
    return pg_fetch_result(pg_query_params($connection, $sql, $params), 0, 0);
}

it('lets a delete and a same-name create queue instead of deadlocking', function (): void {
    DB::rollBack();

    $setup = deleteRaceConnection();
    $slug = 'race-'.bin2hex(random_bytes(4));
    $tenantId = (int) deleteRaceValue($setup, "insert into tenants (name, slug, plan, created_at, updated_at) values ('Race Inc', $1, 'free', now(), now()) returning id", [$slug]);
    $userId = (int) deleteRaceValue($setup, "insert into users (name, email, password, created_at, updated_at) values ('Racer', $1, 'x', now(), now()) returning id", [$slug.'@example.test']);
    $creator = deleteRaceConnection();

    try {
        pg_query($setup, 'begin');
        pg_query_params($setup, "select set_config('app.tenant_id', $1, true)", [(string) $tenantId]);
        pg_query_params($setup, "insert into memberships (tenant_id, user_id, role, created_at, updated_at) values ($1, $2, 'owner', now(), now())", [$tenantId, $userId]);
        pg_query_params($setup, "insert into usage_counters (tenant_id, resource, value) values ($1, 'projects', 1), ($1, 'members', 1)", [$tenantId]);
        $projectId = (int) deleteRaceValue($setup, "insert into projects (tenant_id, name, created_by, created_at, updated_at) values ($1, 'Alpha', $2, now(), now()) returning id", [$tenantId, $userId]);
        pg_query($setup, 'commit');

        $started = false;

        DB::connection()->beforeExecuting(function (string $query) use (&$started, $creator, $tenantId, $userId): void {
            if ($started || ! str_starts_with($query, 'update "usage_counters"') || ! str_contains($query, '- 1')) {
                return;
            }

            $started = true;
            pg_query($creator, 'begin');
            pg_query_params($creator, "select set_config('app.tenant_id', $1, true)", [(string) $tenantId]);
            pg_send_query($creator, sprintf(
                "update usage_counters set value = value + 1 where tenant_id = %d and resource = 'projects' and value < 3;
                 insert into projects (tenant_id, name, created_by, created_at, updated_at) values (%d, 'Alpha', %d, now(), now())",
                $tenantId, $tenantId, $userId,
            ));
            usleep(300_000);
        });

        $this->actingAs(User::findOrFail($userId))
            ->delete("http://{$slug}.tenantbase.test/projects/{$projectId}")
            ->assertRedirect('/projects');

        expect($started)->toBeTrue();

        $errors = [];
        while (($result = pg_get_result($creator)) !== false) {
            $errors[] = (string) pg_result_error_field($result, PGSQL_DIAG_SQLSTATE);
        }
        pg_query($creator, 'commit');

        // Neither side was picked as a deadlock victim (40P01): the create
        // waited for the delete, then took the freed slot and the free name.
        expect($errors)->toBe(['', '']);

        pg_query($setup, 'begin');
        pg_query_params($setup, "select set_config('app.tenant_id', $1, true)", [(string) $tenantId]);
        $names = pg_fetch_all_columns(pg_query($setup, 'select name from projects order by id'));
        $used = (int) deleteRaceValue($setup, "select value from usage_counters where resource = 'projects'");
        pg_query($setup, 'commit');

        expect($names)->toBe(['Alpha'])->and($used)->toBe(1);
    } finally {
        // A failed run can leave the create waiting or its transaction open,
        // holding locks the cleanup below would queue behind.
        if (pg_connection_busy($creator)) {
            pg_cancel_query($creator);
        }
        while (pg_get_result($creator) !== false);
        pg_query($creator, 'rollback');

        // The cascade removes the tenant's memberships, projects and counters.
        pg_query_params($setup, 'delete from tenants where id = $1', [$tenantId]);
        pg_query_params($setup, 'delete from users where id = $1', [$userId]);
    }
});
