<?php

use App\Http\Controllers\ProjectController;
use App\Models\Membership;
use App\Models\Project;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use TenantBase\Tenancy\Exceptions\MissingTenantContext;
use TenantBase\Tenancy\Exceptions\PlanLimitExceeded;
use TenantBase\Tenancy\Tenancy;
use TenantBase\Tenancy\UsageMeter;

beforeEach(function (): void {
    $this->tenancy = app(Tenancy::class);
    $this->meter = app(UsageMeter::class);
    $this->owner = User::factory()->create();
    $this->tenant = Tenant::provision('Acme Inc', 'acme', 'free', $this->owner);
});

afterEach(function (): void {
    $this->tenancy->deactivate();
    Project::flushEventListeners();
});

function gauge(Tenant $tenant, string $resource): int
{
    return app(Tenancy::class)->runAs($tenant, fn (): int => app(UsageMeter::class)->used($resource));
}

function createProject(Tenant $tenant, string $name): TestResponse
{
    return test()->post("http://{$tenant->slug}.tenantbase.test/projects", ['name' => $name]);
}

it('seeds the gauges when a tenant is provisioned', function (): void {
    expect(gauge($this->tenant, 'projects'))->toBe(0)
        ->and(gauge($this->tenant, 'members'))->toBe(1);
});

it('stops creating projects at the plan limit', function (): void {
    $this->actingAs($this->owner);

    foreach (['Apollo', 'Gemini', 'Mercury'] as $name) {
        createProject($this->tenant, $name)->assertRedirect('/projects')->assertSessionHas('status');
    }

    createProject($this->tenant, 'Artemis')
        ->assertRedirect('/projects')
        ->assertSessionHas('error', 'Your plan allows 3 projects. Delete one or upgrade to create more.');

    expect($this->tenancy->runAs($this->tenant, fn (): int => Project::count()))->toBe(3)
        ->and(gauge($this->tenant, 'projects'))->toBe(3);
});

it('frees a slot when a project is deleted', function (): void {
    $this->actingAs($this->owner);

    foreach (['Apollo', 'Gemini', 'Mercury'] as $name) {
        createProject($this->tenant, $name);
    }

    $project = $this->tenancy->runAs($this->tenant, fn () => Project::firstWhere('name', 'Apollo'));
    $this->delete("http://acme.tenantbase.test/projects/{$project->id}")->assertRedirect('/projects');
    expect(gauge($this->tenant, 'projects'))->toBe(2);

    createProject($this->tenant, 'Artemis')->assertSessionHas('status');
    expect(gauge($this->tenant, 'projects'))->toBe(3);
});

it('applies the limits of the tenant plan', function (): void {
    $this->tenant->forceFill(['plan' => 'pro'])->save();
    $this->actingAs($this->owner);

    foreach (['Apollo', 'Gemini', 'Mercury', 'Artemis'] as $name) {
        createProject($this->tenant, $name)->assertSessionHas('status');
    }

    expect(gauge($this->tenant, 'projects'))->toBe(4);
});

it('counts without a ceiling when the plan limit is null', function (): void {
    config(['plans.plans.free.limits.projects' => null]);

    $this->tenancy->runAs($this->tenant, function (): void {
        foreach (range(1, 5) as $ignored) {
            $this->meter->increment('projects');
        }
    });

    expect(gauge($this->tenant, 'projects'))->toBe(5);
});

it('falls back to the default plan when the tenant plan is gone', function (): void {
    Log::spy();
    $this->tenant->forceFill(['plan' => 'legacy'])->save();

    $limit = $this->tenancy->runAs($this->tenant, fn (): ?int => $this->meter->limit('projects'));

    expect($limit)->toBe(3);
    Log::shouldHaveReceived('warning')->with('usage.unknown_plan', Mockery::type('array'))->once();
});

it('gives the slot back when the insert it paid for fails', function (): void {
    // Simulate losing the race on the unique name: another request inserts the
    // same name between validation and our insert.
    Project::creating(function (Project $project): void {
        DB::table('projects')->insert(['tenant_id' => app(Tenancy::class)->id(), 'name' => $project->name]);
    });

    $this->actingAs($this->owner);
    createProject($this->tenant, 'Apollo')->assertSessionHasErrors('name');

    expect(gauge($this->tenant, 'projects'))->toBe(0)
        ->and($this->tenancy->runAs($this->tenant, fn (): int => Project::count()))->toBe(0);
});

it('fails closed and logs when a counter row is missing', function (): void {
    Log::spy();
    $tenant = $this->tenant;

    $this->tenancy->runAs($tenant, fn () => DB::table('usage_counters')->where('resource', 'projects')->delete());

    expect(fn () => $this->tenancy->runAs($tenant, fn () => $this->meter->increment('projects')))
        ->toThrow(PlanLimitExceeded::class);
    Log::shouldHaveReceived('error')
        ->with('usage.counter_missing', ['tenant_id' => $tenant->id, 'resource' => 'projects'])
        ->once();
});

it('never drives a gauge below zero', function (): void {
    Log::spy();

    $this->tenancy->runAs($this->tenant, fn () => $this->meter->decrement('projects'));

    expect(gauge($this->tenant, 'projects'))->toBe(0);
    Log::shouldHaveReceived('warning')->with('usage.counter_drift', Mockery::type('array'))->once();
});

it('gives a member slot back when a member is removed', function (): void {
    $member = User::factory()->create();
    $membership = $this->tenancy->runAs($this->tenant, function () use ($member): Membership {
        $this->meter->increment('members');

        return Membership::factory()->create(['tenant_id' => $this->tenant->id, 'user_id' => $member->id]);
    });
    expect(gauge($this->tenant, 'members'))->toBe(2);

    $this->actingAs($this->owner)
        ->delete("http://acme.tenantbase.test/members/{$membership->id}")
        ->assertRedirect('/members');

    expect(gauge($this->tenant, 'members'))->toBe(1);
});

it('refuses to meter without a tenant context', function (): void {
    expect(fn () => $this->meter->increment('projects'))->toThrow(MissingTenantContext::class);

    expect(fn () => $this->tenancy->withoutTenancy('test: metering inside a bypass', fn () => $this->meter->increment('projects')))
        ->toThrow(MissingTenantContext::class);
});

it('renders the limit as the JSON error envelope', function (): void {
    $response = (new PlanLimitExceeded('projects', 3))->render(request()->duplicate(server: ['HTTP_ACCEPT' => 'application/json']));

    expect($response->getStatusCode())->toBe(422)
        ->and($response->getData(true))->toBe(['error' => [
            'code' => 'plan_limit_reached',
            'message' => 'Your plan allows 3 projects. Delete one or upgrade to create more.',
        ]]);
});

it('backfills counters for tenants that predate the table', function (): void {
    $member = User::factory()->create();
    $this->tenancy->runAs($this->tenant, function () use ($member): void {
        Membership::factory()->create(['tenant_id' => $this->tenant->id, 'user_id' => $member->id]);
        Project::factory()->count(2)->create(['tenant_id' => $this->tenant->id]);
    });
    $empty = Tenant::factory()->create();

    // PostgreSQL DDL is transactional, so re-running the migration here is
    // undone with the rest of the test.
    $migration = require database_path('migrations/2026_07_30_000001_create_usage_counters_table.php');
    $migration->down();
    $migration->up();

    expect(gauge($this->tenant, 'projects'))->toBe(2)
        ->and(gauge($this->tenant, 'members'))->toBe(2)
        ->and(gauge($empty, 'projects'))->toBe(0)
        ->and(gauge($empty, 'members'))->toBe(0)
        ->and(DB::selectOne("select current_setting('app.tenant_id', true) as value")->value)->toBe('');
});

it('returns a project slot once when the same project is deleted twice', function (): void {
    $this->actingAs($this->owner);
    createProject($this->tenant, 'Apollo');
    createProject($this->tenant, 'Gemini');

    // A double-clicked Delete: both requests bound the project before either
    // one deleted it, so the second still holds the row the first removed.
    $stale = $this->tenancy->runAs($this->tenant, fn (): Project => Project::query()->where('name', 'Apollo')->firstOrFail());

    $this->delete("http://acme.tenantbase.test/projects/{$stale->id}")->assertRedirect('/projects');
    $this->tenancy->runAs($this->tenant, fn () => app(ProjectController::class)->destroy($stale));

    expect($this->tenancy->runAs($this->tenant, fn (): int => Project::count()))->toBe(1)
        ->and(gauge($this->tenant, 'projects'))->toBe(1);
});

it('returns a member slot once when the same member is removed twice', function (): void {
    $member = User::factory()->create();
    $membership = $this->tenancy->runAs($this->tenant, function () use ($member): Membership {
        $this->meter->increment('members');

        return Membership::factory()->create(['tenant_id' => $this->tenant->id, 'user_id' => $member->id]);
    });

    $this->actingAs($this->owner)
        ->delete("http://acme.tenantbase.test/members/{$membership->id}")
        ->assertRedirect('/members');
    $this->tenancy->runAs($this->tenant, fn () => $membership->removeFromWorkspace());

    expect(gauge($this->tenant, 'members'))->toBe(1);
});
