<?php

use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use TenantBase\Tenancy\Tenancy;

/**
 * The database cache store is a cache, not tenant data: it must behave the
 * same as Redis or files would. Its statements run on their own connection,
 * outside the request transaction, so a request that ends in a client error
 * keeps what it cached, and a cache lock is visible to other requests at once.
 * Those writes commit, so each test clears the cache tables itself.
 */
beforeEach(function (): void {
    $this->tenancy = app(Tenancy::class);
    $this->user = User::factory()->create();
    $this->tenant = Tenant::factory()->create(['slug' => 'acme']);
    clearDatabaseCache();
});

afterEach(function (): void {
    $this->tenancy->deactivate();
    clearDatabaseCache();
});

function cacheProbeRoute(string $uri, Closure $action): void
{
    Route::middleware(['web', 'tenant.resolve', 'tenant.context'])
        ->domain('{tenant_slug}.tenantbase.test')
        ->get($uri, $action);
}

it('keeps cache writes made by a request that ends in a client error', function (int $status): void {
    cacheProbeRoute('/cache-probe', function () use ($status) {
        Cache::store('database')->put('landlord-key', 'kept', 60);
        app(Tenancy::class)->cache('database')->put('tenant-key', 'kept', 60);

        abort($status);
    });

    $this->actingAs($this->user)
        ->get('http://acme.tenantbase.test/cache-probe')
        ->assertStatus($status);

    expect(Cache::store('database')->get('landlord-key'))->toBe('kept')
        ->and($this->tenancy->runAs($this->tenant, fn () => $this->tenancy->cache('database')->get('tenant-key')))->toBe('kept');
})->with([403, 422, 429]);

it('keeps the request transaction usable when a cache lock is already taken', function (): void {
    cacheProbeRoute('/lock-probe', function () {
        $first = Cache::store('database')->lock('report', 10);
        $second = Cache::store('database')->lock('report', 10);

        return response()->json([
            'first' => $first->get(),
            'second' => $second->get(),
            // A failed lock insert inside the request transaction would have
            // aborted it, and this read would fail.
            'tenant' => (int) DB::selectOne("select current_setting('app.tenant_id', true) as id")->id,
        ]);
    });

    $this->actingAs($this->user)
        ->getJson('http://acme.tenantbase.test/lock-probe')
        ->assertOk()
        ->assertExactJson(['first' => true, 'second' => false, 'tenant' => $this->tenant->id]);
});

it('runs the database cache on a connection of its own', function (): void {
    $cache = Cache::store('database')->getStore();

    expect($cache->getConnection()->getName())->not->toBe(DB::connection()->getName());
});
