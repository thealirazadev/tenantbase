<?php

use App\Models\Membership;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use TenantBase\Tenancy\Tenancy;

afterEach(function (): void {
    app(Tenancy::class)->deactivate();
});

it('suspends a tenant addressed by slug and logs it', function (): void {
    Log::spy();
    $tenant = Tenant::factory()->create(['slug' => 'acme']);

    $this->artisan('tenant:suspend', ['tenant' => 'acme'])
        ->expectsOutputToContain("Tenant acme (id {$tenant->id}) suspended at")
        ->assertSuccessful();

    expect($tenant->refresh()->isSuspended())->toBeTrue();
    Log::shouldHaveReceived('info')
        ->with('tenant.suspended', ['tenant_id' => $tenant->id, 'slug' => 'acme'])
        ->once();
});

it('suspends a tenant addressed by id', function (): void {
    $tenant = Tenant::factory()->create();

    $this->artisan('tenant:suspend', ['tenant' => (string) $tenant->id])->assertSuccessful();

    expect($tenant->refresh()->isSuspended())->toBeTrue();
});

it('prefers an exact numeric slug over an id', function (): void {
    // "007" is a valid slug and also reads as id 7: the slug must win.
    $other = Tenant::factory()->create();
    $key = str_pad((string) $other->id, 3, '0', STR_PAD_LEFT);
    $numeric = Tenant::factory()->create(['slug' => $key]);

    $this->artisan('tenant:suspend', ['tenant' => $key])->assertSuccessful();

    expect($numeric->refresh()->isSuspended())->toBeTrue()
        ->and($other->refresh()->isSuspended())->toBeFalse();
});

it('keeps the original timestamp when suspended twice', function (): void {
    $suspendedAt = Carbon::parse('2026-01-15 09:30:00');
    $tenant = Tenant::factory()->create(['slug' => 'acme']);
    $tenant->forceFill(['suspended_at' => $suspendedAt])->save();

    $this->artisan('tenant:suspend', ['tenant' => 'acme'])
        ->expectsOutputToContain('was already suspended at 2026-01-15T09:30:00')
        ->assertSuccessful();

    expect($tenant->refresh()->suspended_at->equalTo($suspendedAt))->toBeTrue();
});

it('blocks the workspace once suspended and serves it again once lifted', function (): void {
    $user = User::factory()->create();
    $tenant = Tenant::provision('Acme Inc', 'acme', 'free', $user);
    $url = 'http://acme.tenantbase.test/';

    $this->actingAs($user)->get($url)->assertOk();

    $this->artisan('tenant:suspend', ['tenant' => 'acme'])->assertSuccessful();
    $this->actingAs($user)->getJson($url)
        ->assertForbidden()
        ->assertJsonPath('error.code', 'tenant_suspended');

    $this->artisan('tenant:unsuspend', ['tenant' => 'acme'])
        ->expectsOutput("Tenant acme (id {$tenant->id}) is active again.")
        ->assertSuccessful();
    $this->actingAs($user)->get($url)->assertOk();

    // Suspension never touches tenant data.
    expect(app(Tenancy::class)->runAs($tenant, fn (): int => Membership::count()))->toBe(1);
});

it('reports a tenant that is not suspended', function (): void {
    $tenant = Tenant::factory()->create(['slug' => 'acme']);

    $this->artisan('tenant:unsuspend', ['tenant' => 'acme'])
        ->expectsOutput("Tenant acme (id {$tenant->id}) is not suspended.")
        ->assertSuccessful();
});

it('fails on an unknown tenant', function (string $command, string $key): void {
    Tenant::factory()->create(['slug' => 'acme']);

    $this->artisan($command, ['tenant' => $key])
        ->expectsOutputToContain("No tenant matches [{$key}].")
        ->assertFailed();

    expect(Tenant::whereNotNull('suspended_at')->count())->toBe(0);
})->with([
    ['tenant:suspend', 'nope'],
    ['tenant:suspend', '999999'],
    ['tenant:unsuspend', 'nope'],
    ['tenant:suspend', '99999999999999999999999'],
]);
