<?php

use App\Models\Tenant;
use Illuminate\Cache\ArrayStore;
use Illuminate\Support\Facades\Cache;
use TenantBase\Tenancy\Cache\TenantCacheStore;
use TenantBase\Tenancy\Exceptions\MissingTenantContext;
use TenantBase\Tenancy\Tenancy;

beforeEach(function (): void {
    $this->tenancy = app(Tenancy::class);
    $this->acme = Tenant::factory()->create();
    $this->globex = Tenant::factory()->create();
    clearDatabaseCache();
});

afterEach(function (): void {
    $this->tenancy->deactivate();
    clearDatabaseCache();
});

/**
 * Runs the callback with the given tenant's cache, in that tenant's context.
 */
function withTenantCache(Tenant $tenant, Closure $callback, ?string $store = null): mixed
{
    $tenancy = app(Tenancy::class);

    return $tenancy->runAs($tenant, fn (): mixed => $callback($tenancy->cache($store)));
}

it('refuses to hand out a tenant cache with no tenant context', function (): void {
    expect(fn () => $this->tenancy->cache())->toThrow(MissingTenantContext::class);
});

it('refuses inside the landlord bypass too', function (): void {
    expect(fn () => $this->tenancy->withoutTenancy('test: cache in bypass', fn () => $this->tenancy->cache()))
        ->toThrow(MissingTenantContext::class);
});

it('keeps the same key apart for two tenants', function (): void {
    withTenantCache($this->acme, fn ($cache) => $cache->put('plan', 'acme-plan', 60));
    withTenantCache($this->globex, fn ($cache) => $cache->put('plan', 'globex-plan', 60));

    expect(withTenantCache($this->acme, fn ($cache) => $cache->get('plan')))->toBe('acme-plan')
        ->and(withTenantCache($this->globex, fn ($cache) => $cache->get('plan')))->toBe('globex-plan')
        ->and(Cache::get('plan'))->toBeNull()
        ->and(Cache::get("t{$this->acme->id}:plan"))->toBe('acme-plan');
});

it('scopes many, putMany, remember, increment, add and forget', function (): void {
    withTenantCache($this->acme, function ($cache): void {
        $cache->putMany(['a' => 1, 'b' => 2], 60);
        $cache->increment('a', 5);
        $cache->remember('c', 60, fn (): int => 3);
        $cache->add('d', 'first', 60);
        $cache->add('d', 'second', 60);
    });
    withTenantCache($this->globex, fn ($cache) => $cache->put('a', 100, 60));

    $acme = withTenantCache($this->acme, fn ($cache) => $cache->many(['a', 'b', 'c', 'd', 'missing']));

    expect($acme)->toBe(['a' => 6, 'b' => 2, 'c' => 3, 'd' => 'first', 'missing' => null]);

    withTenantCache($this->globex, fn ($cache) => $cache->forget('b'));
    withTenantCache($this->acme, fn ($cache) => $cache->forget('a'));

    expect(withTenantCache($this->acme, fn ($cache) => [$cache->get('a'), $cache->get('b')]))->toBe([null, 2])
        ->and(withTenantCache($this->globex, fn ($cache) => $cache->get('a')))->toBe(100);
});

it('refuses to flush, which would erase every tenant', function (): void {
    withTenantCache($this->globex, fn ($cache) => $cache->put('plan', 'globex-plan', 60));

    expect(fn () => withTenantCache($this->acme, fn ($cache) => $cache->flush()))
        ->toThrow(LogicException::class);

    expect(withTenantCache($this->globex, fn ($cache) => $cache->get('plan')))->toBe('globex-plan');
});

it('gives each tenant its own locks', function (): void {
    $acmeLock = withTenantCache($this->acme, fn ($cache) => $cache->lock('import', 10));
    $acmeAgain = withTenantCache($this->acme, fn ($cache) => $cache->lock('import', 10));
    $globexLock = withTenantCache($this->globex, fn ($cache) => $cache->lock('import', 10));

    expect($acmeLock->get())->toBeTrue()
        ->and($acmeAgain->get())->toBeFalse()
        ->and($globexLock->get())->toBeTrue();
});

it('isolates tenants on the database store as well', function (): void {
    withTenantCache($this->acme, function ($cache): void {
        $cache->put('plan', 'acme-plan', 60);
        $cache->add('seen', true, 60);
    }, 'database');

    expect(withTenantCache($this->globex, fn ($cache) => [$cache->get('plan'), $cache->add('seen', true, 60)], 'database'))
        ->toBe([null, true])
        ->and(withTenantCache($this->acme, fn ($cache) => $cache->get('plan'), 'database'))->toBe('acme-plan')
        ->and(Cache::store('database')->getStore()->getConnection()->table('cache')->pluck('key')->all())->toEqualCanonicalizing([
            Cache::store('database')->getPrefix()."t{$this->acme->id}:plan",
            Cache::store('database')->getPrefix()."t{$this->acme->id}:seen",
            Cache::store('database')->getPrefix()."t{$this->globex->id}:seen",
        ]);
});

it('cannot let one tenant id spell a key of another', function (): void {
    $store = new ArrayStore;
    $one = new TenantCacheStore($store, 't1:');
    $twelve = new TenantCacheStore($store, 't12:');

    $one->put('2:secret', 'tenant one', 60);

    expect($twelve->get('secret'))->toBeNull()
        ->and($one->getPrefix())->toBe('t1:');
});
