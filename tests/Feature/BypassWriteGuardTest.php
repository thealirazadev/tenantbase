<?php

use App\Models\Project;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use TenantBase\Tenancy\Exceptions\BypassWriteRefused;
use TenantBase\Tenancy\Tenancy;

/**
 * withoutTenancy() is read-only for tenant data. The database policies keep a
 * write inside it from reaching another tenant, but on their own they do it
 * quietly: the statement matches no rows and the caller never finds out. These
 * tests pin the loud half, raised before the statement is sent.
 */
beforeEach(function (): void {
    $this->tenancy = app(Tenancy::class);
    $this->acme = Tenant::factory()->create(['slug' => 'acme']);
    $this->globex = Tenant::factory()->create(['slug' => 'globex']);

    $this->acmeProject = $this->tenancy->runAs($this->acme, fn () => Project::factory()->create(['tenant_id' => $this->acme->id, 'name' => 'Apollo']));
    $this->globexProject = $this->tenancy->runAs($this->globex, fn () => Project::factory()->create(['tenant_id' => $this->globex->id, 'name' => 'Gemini']));
});

afterEach(function (): void {
    $this->tenancy->deactivate();
});

/**
 * Every project name, read under each tenant's own context.
 *
 * @return array<int, string>
 */
function bypassProjectNames(Tenant ...$tenants): array
{
    return collect($tenants)
        ->flatMap(fn (Tenant $tenant) => app(Tenancy::class)->runAs($tenant, fn () => Project::query()->pluck('name')))
        ->sort()
        ->values()
        ->all();
}

it('refuses an update of another tenant row inside a bypass', function (): void {
    $this->tenancy->runAs($this->acme, function (): void {
        $this->tenancy->withoutTenancy('test: cross-tenant update', function (): void {
            $foreign = Project::query()->findOrFail($this->globexProject->id);
            $foreign->name = 'Hijacked';

            expect(fn () => $foreign->save())->toThrow(BypassWriteRefused::class, 'update [projects]');
        });
    });

    expect(bypassProjectNames($this->acme, $this->globex))->toBe(['Apollo', 'Gemini']);
});

it('refuses unscoped updates, deletes and inserts on tenant tables inside a bypass', function (string $label, Closure $write): void {
    $this->tenancy->withoutTenancy("test: landlord {$label}", function () use ($write): void {
        expect($write)->toThrow(BypassWriteRefused::class);

        // The refusal happens before the statement is sent, so the
        // transaction is still usable afterwards.
        expect(DB::selectOne('select 1 as ok')->ok)->toBe(1);
    });

    expect(bypassProjectNames($this->acme, $this->globex))->toBe(['Apollo', 'Gemini']);
})->with([
    'eloquent update' => ['update', fn () => Project::query()->update(['name' => 'Renamed'])],
    'builder update' => ['update', fn () => DB::table('projects')->update(['name' => 'Renamed'])],
    'builder delete' => ['delete', fn () => DB::table('projects')->delete()],
    'raw delete' => ['delete', fn () => DB::delete('delete from projects')],
    'increment' => ['increment', fn () => DB::table('usage_counters')->increment('value')],
    'insert' => ['insert', fn () => DB::table('projects')->insert(['tenant_id' => 1, 'name' => 'Sneaky'])],
    'upsert' => ['upsert', fn () => DB::table('projects')->upsert([['tenant_id' => 1, 'name' => 'Sneaky']], ['tenant_id', 'name'], ['name'])],
    'truncate' => ['truncate', fn () => DB::statement('truncate projects cascade')],
]);

it('refuses row locks on tenant tables inside a bypass', function (Closure $lock): void {
    $this->tenancy->runAs($this->acme, function () use ($lock): void {
        $this->tenancy->withoutTenancy('test: cross-tenant lock', function () use ($lock): void {
            expect($lock)->toThrow(BypassWriteRefused::class, 'lock rows of [projects]');
        });
    });
})->with([
    'eloquent for update' => [fn () => Project::query()->lockForUpdate()->get()],
    'builder for share' => [fn () => DB::table('projects')->sharedLock()->get()],
    'raw skip locked' => [fn () => DB::select('select * from "projects" for update skip locked')],
]);

it('keeps landlord tables writable inside a bypass', function (): void {
    $user = User::factory()->create(['name' => 'Before']);

    $this->tenancy->withoutTenancy('test: landlord write', function () use ($user): void {
        DB::table('users')->where('id', $user->id)->update(['name' => 'After']);
        Tenant::query()->whereKey($this->acme->id)->lockForUpdate()->first()->update(['name' => 'Acme Renamed']);
    });

    expect($user->fresh()->name)->toBe('After')
        ->and($this->acme->fresh()->name)->toBe('Acme Renamed');
});

it('lets runAs write inside a bypass', function (): void {
    $this->tenancy->withoutTenancy('test: per-tenant write from a landlord loop', function (): void {
        $this->tenancy->runAs($this->globex, function (): void {
            Project::query()->whereKey($this->globexProject->id)->lockForUpdate()->first()->update(['name' => 'Gemini II']);
        });

        // Back in the bypass, the guard is on again.
        expect(fn () => DB::table('projects')->delete())->toThrow(BypassWriteRefused::class);
    });

    expect(bypassProjectNames($this->acme, $this->globex))->toBe(['Apollo', 'Gemini II']);
});

it('leaves writes outside a bypass alone', function (): void {
    $this->tenancy->runAs($this->acme, function (): void {
        DB::table('projects')->update(['name' => 'Apollo II']);
    });

    expect(bypassProjectNames($this->acme, $this->globex))->toBe(['Apollo II', 'Gemini']);
});
