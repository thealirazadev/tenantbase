<?php

use App\Models\Membership;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use TenantBase\Tenancy\Http\Middleware\SetTenantContext;
use TenantBase\Tenancy\Tenancy;

beforeEach(function (): void {
    $this->tenancy = app(Tenancy::class);
    $this->user = User::factory()->create();
    $this->tenant = Tenant::factory()->create(['slug' => 'acme']);
});

afterEach(function (): void {
    $this->tenancy->deactivate();
});

function probeRoute(string $uri, Closure $action): void
{
    Route::middleware(['web', 'tenant.resolve', 'tenant.context'])
        ->domain('{tenant_slug}.tenantbase.test')
        ->get($uri, $action);
}

/** A probe action that writes one membership, then answers with $after. */
function writeThen(Closure $after): Closure
{
    return function () use ($after): mixed {
        Membership::factory()->create(['tenant_id' => app(Tenancy::class)->id()]);

        return $after(request());
    };
}

function survivingMemberships(Tenant $tenant): int
{
    return app(Tenancy::class)->runAs($tenant, fn (): int => Membership::count());
}

it('opens a transaction and sets the tenant setting for the request', function (): void {
    probeRoute('/context-probe', fn () => response()->json([
        'setting' => DB::selectOne("select current_setting('app.tenant_id', true) as value")->value,
        'transaction_level' => DB::transactionLevel(),
        'tenancy_id' => app(Tenancy::class)->id(),
    ]));

    $this->actingAs($this->user)
        ->getJson('http://acme.tenantbase.test/context-probe')
        ->assertOk()
        ->assertJson([
            'setting' => (string) $this->tenant->id,
            'tenancy_id' => $this->tenant->id,
        ])
        ->assertJsonPath('transaction_level', fn (int $level): bool => $level > 0);
});

it('clears the context after the response is built', function (): void {
    probeRoute('/context-probe', fn () => response()->noContent());

    $this->actingAs($this->user)->get('http://acme.tenantbase.test/context-probe');

    expect($this->tenancy->id())->toBeNull()
        ->and(DB::selectOne("select current_setting('app.tenant_id', true) as value")->value)->toBe('');
});

it('rolls the request transaction back when the action throws', function (): void {
    probeRoute('/context-probe', function (): void {
        Membership::factory()->create(['tenant_id' => app(Tenancy::class)->id()]);

        throw new RuntimeException('boom');
    });

    $this->actingAs($this->user)
        ->get('http://acme.tenantbase.test/context-probe')
        ->assertStatus(500);

    $survivors = $this->tenancy->runAs($this->tenant, fn (): int => Membership::count());

    expect($survivors)->toBe(0);
});

describe('commit rule', function (): void {
    beforeEach(function (): void {
        // A role that bypasses RLS would make every count below meaningless.
        $role = DB::selectOne('select rolsuper, rolbypassrls from pg_roles where rolname = current_user');

        expect($role->rolsuper)->toBeFalse()
            ->and($role->rolbypassrls)->toBeFalse();
    });

    it('commits a successful response', function (): void {
        probeRoute('/write', writeThen(fn () => response()->json([], 201)));

        $this->actingAs($this->user)
            ->getJson('http://acme.tenantbase.test/write')
            ->assertCreated();

        expect(survivingMemberships($this->tenant))->toBe(1);
    });

    it('commits a plain redirect', function (): void {
        probeRoute('/write', writeThen(fn () => redirect('/projects')));

        $this->actingAs($this->user)
            ->get('http://acme.tenantbase.test/write')
            ->assertRedirect('/projects');

        expect(survivingMemberships($this->tenant))->toBe(1);
    });

    it('rolls back a write followed by a 422 validation failure', function (): void {
        probeRoute('/write', writeThen(function (): never {
            throw ValidationException::withMessages(['name' => 'Taken.']);
        }));

        $this->actingAs($this->user)
            ->getJson('http://acme.tenantbase.test/write')
            ->assertUnprocessable();

        expect(survivingMemberships($this->tenant))->toBe(0);
    });

    it('rolls back a validation failure that the handler turns into a redirect', function (): void {
        probeRoute('/write', writeThen(function (): never {
            throw ValidationException::withMessages(['name' => 'Taken.']);
        }));

        $this->actingAs($this->user)
            ->from('http://acme.tenantbase.test/projects/create')
            ->get('http://acme.tenantbase.test/write')
            ->assertRedirect('http://acme.tenantbase.test/projects/create')
            ->assertSessionHasErrors('name');

        expect(survivingMemberships($this->tenant))->toBe(0);
    });

    it('rolls back a write followed by an authorization failure', function (): void {
        probeRoute('/write', writeThen(function (): never {
            throw new AuthorizationException('Not yours.');
        }));

        $this->actingAs($this->user)
            ->getJson('http://acme.tenantbase.test/write')
            ->assertForbidden();

        expect(survivingMemberships($this->tenant))->toBe(0);
    });

    it('rolls back a 4xx response returned without an exception', function (): void {
        probeRoute('/write', writeThen(fn () => response()->json(['error' => 'conflict'], 409)));

        $this->actingAs($this->user)
            ->getJson('http://acme.tenantbase.test/write')
            ->assertConflict();

        expect(survivingMemberships($this->tenant))->toBe(0);
    });

    it('keeps the writes of a client error when the request opts in', function (): void {
        probeRoute('/write', writeThen(function (Request $request): never {
            SetTenantContext::keepWritesOnClientError($request);

            throw ValidationException::withMessages(['code' => 'Wrong code.']);
        }));

        $this->actingAs($this->user)
            ->getJson('http://acme.tenantbase.test/write')
            ->assertUnprocessable();

        expect(survivingMemberships($this->tenant))->toBe(1);
    });

    it('still rolls back a server error when the request opted in', function (): void {
        probeRoute('/write', writeThen(function (Request $request): never {
            SetTenantContext::keepWritesOnClientError($request);

            throw new RuntimeException('boom');
        }));

        $this->actingAs($this->user)
            ->get('http://acme.tenantbase.test/write')
            ->assertStatus(500);

        expect(survivingMemberships($this->tenant))->toBe(0);
    });
});
