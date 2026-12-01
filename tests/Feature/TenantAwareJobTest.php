<?php

use App\Models\Project;
use App\Models\Tenant;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use TenantBase\Tenancy\Exceptions\MissingTenantContext;
use TenantBase\Tenancy\Exceptions\TenantJobOrphaned;
use TenantBase\Tenancy\Jobs\RestoreTenantContext;
use TenantBase\Tenancy\Jobs\TenantAware;
use TenantBase\Tenancy\Tenancy;

/**
 * Records what a job can see from inside the worker, using raw SQL for the
 * row count so the assertion holds even without the Eloquent scope.
 */
class RecordTenantView implements ShouldQueue
{
    use Queueable, TenantAware;

    /** @var list<array{label: string, tenant: int|null, setting: string, projects: int}> */
    public static array $seen = [];

    public function __construct(public string $label = 'job') {}

    public function handle(Tenancy $tenancy): void
    {
        self::$seen[] = [
            'label' => $this->label,
            'tenant' => $tenancy->id(),
            'setting' => (string) DB::selectOne("select current_setting('app.tenant_id', true) as value")->value,
            'projects' => (int) DB::selectOne('select count(*) as total from projects')->total,
        ];
    }
}

class TenantJobWithoutRestore implements ShouldQueue
{
    use Queueable, TenantAware;

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [];
    }

    public function handle(): void {}
}

function jobTenantWithProjects(int $projects): Tenant
{
    $tenant = Tenant::factory()->create();

    app(Tenancy::class)->runAs($tenant, function () use ($tenant, $projects): void {
        Project::factory()->count($projects)->create(['tenant_id' => $tenant->id]);
    });

    return $tenant;
}

function pushJobFor(Tenant $tenant, string $label = 'job'): void
{
    app(Tenancy::class)->runAs($tenant, function () use ($label): void {
        Bus::dispatch((new RecordTenantView($label))->onConnection('database'));
    });
}

function runWorker(): void
{
    Artisan::call('queue:work', ['connection' => 'database', '--stop-when-empty' => true, '--sleep' => 0]);
}

beforeEach(function (): void {
    RecordTenantView::$seen = [];
    $this->tenancy = app(Tenancy::class);
    $this->acme = jobTenantWithProjects(2);
    $this->globex = jobTenantWithProjects(3);
});

afterEach(function (): void {
    $this->tenancy->deactivate();
});

it('stamps the dispatching tenant on the job and its payload', function (): void {
    pushJobFor($this->acme);

    $payload = json_decode(DB::table('jobs')->value('payload'), true);
    $command = unserialize($payload['data']['command']);

    expect($payload['tenant_id'])->toBe($this->acme->id)
        ->and($command->tenantId)->toBe($this->acme->id);
});

it('refuses to dispatch a tenant job with no tenant context', function (): void {
    expect(fn () => Bus::dispatch((new RecordTenantView)->onConnection('database')))
        ->toThrow(MissingTenantContext::class);

    expect(DB::table('jobs')->count())->toBe(0);
});

it('refuses a tenant id chosen by the caller', function (): void {
    $job = (new RecordTenantView)->onConnection('database');
    $job->tenantId = $this->globex->id;

    expect(fn () => $this->tenancy->runAs($this->acme, fn () => Bus::dispatch($job)))
        ->toThrow(LogicException::class, 'names tenant');
});

it('refuses a tenant job whose middleware drops the context restore', function (): void {
    expect(fn () => $this->tenancy->runAs(
        $this->acme,
        fn () => Bus::dispatch((new TenantJobWithoutRestore)->onConnection('database')),
    ))->toThrow(LogicException::class, 'must include');
});

it('runs the job inside its own tenant context and nobody else\'s', function (): void {
    pushJobFor($this->acme, 'acme');
    pushJobFor($this->globex, 'globex');

    runWorker();

    expect(RecordTenantView::$seen)->toBe([
        ['label' => 'acme', 'tenant' => $this->acme->id, 'setting' => (string) $this->acme->id, 'projects' => 2],
        ['label' => 'globex', 'tenant' => $this->globex->id, 'setting' => (string) $this->globex->id, 'projects' => 3],
    ])->and($this->tenancy->hasContext())->toBeFalse();
});

it('keeps the tenant for every job of a chain', function (): void {
    $this->tenancy->runAs($this->globex, function (): void {
        Bus::chain([new RecordTenantView('first'), new RecordTenantView('second')])
            ->onConnection('database')
            ->dispatch();
    });

    runWorker();

    expect(array_column(RecordTenantView::$seen, 'label'))->toBe(['first', 'second'])
        ->and(array_column(RecordTenantView::$seen, 'tenant'))->toBe([$this->globex->id, $this->globex->id])
        ->and(array_column(RecordTenantView::$seen, 'projects'))->toBe([3, 3]);
});

it('fails a job for a suspended tenant permanently', function (): void {
    Log::spy();
    pushJobFor($this->acme);
    $this->acme->forceFill(['suspended_at' => now()])->save();

    runWorker();

    expect(RecordTenantView::$seen)->toBe([])
        ->and(DB::table('jobs')->count())->toBe(0)
        ->and(DB::table('failed_jobs')->count())->toBe(1);

    Log::shouldHaveReceived('warning')
        ->with('tenancy.job_orphaned', Mockery::on(fn (array $context): bool => $context['tenant_id'] === $this->acme->id))
        ->once();
});

it('fails a job for a deleted tenant permanently', function (): void {
    $doomed = Tenant::factory()->create();
    pushJobFor($doomed);
    $doomed->delete();

    runWorker();

    expect(RecordTenantView::$seen)->toBe([])
        ->and(DB::table('failed_jobs')->value('exception'))->toContain('no longer exists');
});

it('drops a context left behind before a worker starts the next job', function (): void {
    Log::spy();
    pushJobFor($this->acme, 'acme');

    // Simulates a previous job that activated a tenant and never cleaned up.
    $this->tenancy->activate($this->globex);

    runWorker();

    expect(RecordTenantView::$seen[0]['tenant'])->toBe($this->acme->id)
        ->and(RecordTenantView::$seen[0]['projects'])->toBe(2)
        ->and($this->tenancy->hasContext())->toBeFalse();

    Log::shouldHaveReceived('warning')->with('tenancy.context_leaked', Mockery::type('array'))->once();
});

it('runs a sync job in the dispatcher\'s tenant and restores the caller context', function (): void {
    $this->tenancy->activate($this->globex);

    $this->tenancy->runAs($this->acme, fn () => Bus::dispatch((new RecordTenantView('sync'))->onConnection('sync')));

    expect(RecordTenantView::$seen[0]['tenant'])->toBe($this->acme->id)
        ->and(RecordTenantView::$seen[0]['projects'])->toBe(2)
        ->and($this->tenancy->id())->toBe($this->globex->id);
});

it('throws instead of running when a job reaches the middleware unstamped', function (): void {
    $ran = false;

    expect(fn () => (new RestoreTenantContext)->handle(new RecordTenantView, function () use (&$ran): void {
        $ran = true;
    }))->toThrow(TenantJobOrphaned::class, 'carries no tenant id');

    expect($ran)->toBeFalse();
});
