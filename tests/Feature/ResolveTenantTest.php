<?php

use App\Models\Membership;
use App\Models\Tenant;
use App\Models\User;
use TenantBase\Tenancy\Tenancy;

beforeEach(function (): void {
    $this->user = User::factory()->create();
});

afterEach(function (): void {
    app(Tenancy::class)->deactivate();
});

it('resolves a tenant from the subdomain', function (): void {
    $tenant = Tenant::factory()->create(['slug' => 'acme', 'name' => 'Acme Inc']);

    app(Tenancy::class)->runAs($tenant, function () use ($tenant): void {
        Membership::factory()->owner()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $this->user->id,
        ]);
    });

    $this->actingAs($this->user)
        ->get('http://acme.tenantbase.test/')
        ->assertOk()
        ->assertSee('Acme Inc');
});

it('returns 404 for an unknown subdomain', function (): void {
    $this->actingAs($this->user)
        ->get('http://nosuchtenant.tenantbase.test/')
        ->assertNotFound();
});

it('returns 403 for a suspended tenant', function (): void {
    Tenant::factory()->suspended()->create(['slug' => 'acme']);

    $this->actingAs($this->user)
        ->get('http://acme.tenantbase.test/')
        ->assertForbidden();
});

it('returns the error envelope to json callers', function (): void {
    $this->actingAs($this->user)
        ->getJson('http://nosuchtenant.tenantbase.test/')
        ->assertNotFound()
        ->assertExactJson([
            'error' => ['code' => 'unknown_tenant', 'message' => 'That workspace does not exist.'],
        ]);
});

it('sends guests to the central login screen', function (): void {
    Tenant::factory()->create(['slug' => 'acme']);

    $this->get('http://acme.tenantbase.test/')
        ->assertRedirect('http://tenantbase.test/login');
});

it('accepts an X-Tenant header that agrees with the subdomain', function (string $header): void {
    $tenant = Tenant::factory()->create(['slug' => 'acme', 'name' => 'Acme Inc']);
    app(Tenancy::class)->runAs($tenant, fn () => Membership::factory()->owner()->create([
        'tenant_id' => $tenant->id,
        'user_id' => $this->user->id,
    ]));

    $this->actingAs($this->user)
        ->get('http://acme.tenantbase.test/', ['X-Tenant' => $header])
        ->assertOk()
        ->assertSee('Acme Inc');
})->with(['acme', 'ACME', ' acme ', '']);

it('refuses a request whose X-Tenant header names another tenant', function (): void {
    $acme = Tenant::factory()->create(['slug' => 'acme']);
    $globex = Tenant::factory()->create(['slug' => 'globex']);

    // A member of both, so a guess either way would have served data.
    foreach ([$acme, $globex] as $tenant) {
        app(Tenancy::class)->runAs($tenant, fn () => Membership::factory()->owner()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $this->user->id,
        ]));
    }

    $this->actingAs($this->user)
        ->getJson('http://acme.tenantbase.test/', ['X-Tenant' => 'globex'])
        ->assertStatus(400)
        ->assertExactJson([
            'error' => [
                'code' => 'tenant_mismatch',
                'message' => 'The X-Tenant header names a different workspace than the address.',
            ],
        ]);

    $this->actingAs($this->user)
        ->get('http://acme.tenantbase.test/', ['X-Tenant' => 'globex'])
        ->assertStatus(400);
});

it('refuses a mismatched header even when the header names no tenant', function (): void {
    Tenant::factory()->create(['slug' => 'acme']);

    $this->actingAs($this->user)
        ->getJson('http://acme.tenantbase.test/', ['X-Tenant' => 'nosuchtenant'])
        ->assertStatus(400)
        ->assertJsonPath('error.code', 'tenant_mismatch');
});
