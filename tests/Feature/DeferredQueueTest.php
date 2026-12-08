<?php

use App\Models\Membership;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use Illuminate\Support\Facades\Concurrency;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Laravel\SerializableClosure\SerializableClosure;
use TenantBase\Tenancy\Jobs\TenantAware;
use TenantBase\Tenancy\Tenancy;

final class DeferredProbeJob implements ShouldQueue
{
    use Queueable;

    /** @var list<array{tenant: int|null}> */
    public static array $runs = [];

    public function handle(): void
    {
        self::$runs[] = ['tenant' => app(Tenancy::class)->id()];
    }
}

final class DeferredTenantProbeJob implements ShouldQueue
{
    use Queueable, TenantAware;

    /** @var list<array{tenant: int|null}> */
    public static array $runs = [];

    public function handle(): void
    {
        self::$runs[] = ['tenant' => app(Tenancy::class)->id()];
    }
}

beforeEach(function (): void {
    DeferredProbeJob::$runs = [];
    DeferredTenantProbeJob::$runs = [];

    $this->tenancy = app(Tenancy::class);
    $this->tenant = Tenant::factory()->create(['slug' => 'acme']);
    $this->member = User::factory()->create();

    $this->tenancy->runAs($this->tenant, function (): void {
        Membership::factory()->owner()->create([
            'tenant_id' => $this->tenant->id,
            'user_id' => $this->member->id,
        ]);
    });

    Route::middleware(['web', 'auth', 'tenant.resolve', 'tenant.context', 'tenant.member'])
        ->domain('{tenant_slug}.'.config('tenantbase.domain'))
        ->post('/_deferred/{connection}/{job}/{status}', function (string $connection, string $job, int $status) {
            ($job === 'tenant' ? DeferredTenantProbeJob::class : DeferredProbeJob::class)::dispatch()
                ->onConnection($connection);

            if ($status === 302) {
                // A handled validation failure: a redirect back, rolled back by SetTenantContext.
                throw ValidationException::withMessages(['name' => 'Required.']);
            }

            return response('', $status);
        });
});

afterEach(function (): void {
    $this->tenancy->deactivate();
});

it('runs a deferred job after a request that commits', function (): void {
    $this->actingAs($this->member)
        ->post('http://acme.tenantbase.test/_deferred/deferred/plain/200')
        ->assertOk();

    expect(DeferredProbeJob::$runs)->toHaveCount(1);
});

it('never runs a deferred job for a request that rolls back', function (int $status): void {
    $this->actingAs($this->member)
        ->post("http://acme.tenantbase.test/_deferred/deferred/plain/{$status}")
        ->assertStatus($status);

    expect(DeferredProbeJob::$runs)->toBe([]);
})->with([500, 422, 302]);

it('runs a deferred tenant-aware job in the tenant that dispatched it', function (): void {
    $this->actingAs($this->member)
        ->post('http://acme.tenantbase.test/_deferred/deferred/tenant/200')
        ->assertOk();

    expect(DeferredTenantProbeJob::$runs)->toBe([['tenant' => $this->tenant->id]])
        ->and($this->tenancy->hasContext())->toBeFalse();
});

it('hands a deferred job over only when the dispatching transaction commits', function (): void {
    $deferred = app(DeferredCallbackCollection::class);

    $this->tenancy->runAs($this->tenant, function () use ($deferred): void {
        DeferredTenantProbeJob::dispatch()->onConnection('deferred');

        expect($deferred)->toHaveCount(0);
    });

    expect($deferred)->toHaveCount(1);

    // Outside HTTP the framework runs deferred callbacks when the command or
    // queued job that registered them finishes.
    $deferred->invoke();

    expect(DeferredTenantProbeJob::$runs)->toBe([['tenant' => $this->tenant->id]]);
});

it('drops a deferred job when the dispatching transaction rolls back', function (): void {
    try {
        $this->tenancy->runAs($this->tenant, function (): void {
            DeferredTenantProbeJob::dispatch()->onConnection('deferred');

            throw new RuntimeException('rolled back');
        });
    } catch (RuntimeException) {
    }

    expect(app(DeferredCallbackCollection::class))->toHaveCount(0);
});

it('gives the background driver a payload stamped at dispatch', function (): void {
    $handedOver = new ArrayObject;
    Concurrency::extend('process', fn () => new class($handedOver)
    {
        public function __construct(private ArrayObject $handedOver) {}

        public function defer(Closure|array $tasks): void
        {
            foreach ((array) $tasks as $task) {
                $this->handedOver[] = $task;
            }
        }
    });

    $this->tenancy->runAs($this->tenant, function () use ($handedOver): void {
        DeferredTenantProbeJob::dispatch()->onConnection('background');

        expect($handedOver)->toHaveCount(0);
    });

    expect($handedOver)->toHaveCount(1);

    // What the child process runs: the closure goes through serialization
    // and runs with no tenant context of its own.
    $task = unserialize(serialize(new SerializableClosure($handedOver[0])))->getClosure();
    $this->tenancy->deactivate();
    $task();

    expect(DeferredTenantProbeJob::$runs)->toBe([['tenant' => $this->tenant->id]]);
});
