<?php

use App\Models\Membership;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Jobs\FakeJob;
use Illuminate\Support\Facades\View;
use TenantBase\Tenancy\Tenancy;

beforeEach(function (): void {
    $this->tenancy = app(Tenancy::class);
    $this->acme = Tenant::factory()->create(['slug' => 'acme', 'name' => 'Acme Inc']);
    $this->globex = Tenant::factory()->create(['slug' => 'globex', 'name' => 'Globex Corp']);
    $this->owner = User::factory()->create();
    $this->outsider = User::factory()->create();

    $this->tenancy->runAs($this->acme, function (): void {
        Membership::factory()->owner()->create([
            'tenant_id' => $this->acme->id,
            'user_id' => $this->owner->id,
        ]);
    });
});

afterEach(function (): void {
    $this->tenancy->deactivate();
});

it('still shares the tenant and role with the views of the request', function (): void {
    $this->actingAs($this->owner)
        ->get('http://acme.tenantbase.test/')
        ->assertOk()
        ->assertSee('Acme Inc')
        ->assertSee('owner');
});

it('forgets the tenant and role once the request has been handled', function (): void {
    $this->actingAs($this->owner)->get('http://acme.tenantbase.test/')->assertOk();

    // One application instance serves every request of a test, as one worker
    // does under Octane: whatever is still shared here leaks into the next.
    expect(View::shared('tenant'))->toBeNull()
        ->and(View::shared('role'))->toBeNull();
});

it('does not carry a role into the next tenant request on the same process', function (): void {
    $this->actingAs($this->owner)->get('http://acme.tenantbase.test/')->assertOk();

    $seen = [];
    View::composer('*', function ($view) use (&$seen): void {
        $seen[] = $view->getFactory()->shared('role');
    });

    // The outsider is refused by EnsureMembership before it shares a role, so
    // anything a view sees as the role here was left by the request before.
    $this->actingAs($this->outsider)->get('http://globex.tenantbase.test/')->assertForbidden();

    expect($seen)->not->toBeEmpty()->each->toBeNull();
});

it('starts each worker job without the previous tenant in the views', function (): void {
    View::share('tenant', $this->acme);
    View::share('role', 'owner');

    event(new JobProcessing('database', new FakeJob));

    expect(View::shared('tenant'))->toBeNull()
        ->and(View::shared('role'))->toBeNull();
});

it('leaves shared data alone for jobs run inline by the sync driver', function (): void {
    View::share('tenant', $this->acme);

    // A sync job runs inside the dispatching request, whose views are still rendering.
    event(new JobProcessing('sync', new FakeJob));

    expect(View::shared('tenant'))->toBe($this->acme);

    View::share('tenant', null);
});
