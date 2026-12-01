<?php

use App\Models\Membership;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Connectors\ConnectorInterface;
use Illuminate\Queue\NullQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use TenantBase\Tenancy\Tenancy;

final class AfterCommitProbeJob implements ShouldQueue
{
    use Queueable;

    public function handle(): void {}
}

/**
 * Stands in for a broker outside PostgreSQL: it records each push the moment
 * Laravel hands it over, which is the moment a real worker could pick it up.
 */
final class RecordingBrokerQueue extends NullQueue
{
    /** @var list<string> */
    public array $pushed = [];

    public function __construct(?bool $dispatchAfterCommit)
    {
        $this->dispatchAfterCommit = $dispatchAfterCommit;
    }

    public function push($job, $data = '', $queue = null)
    {
        return $this->enqueueUsing($job, $this->createPayload($job, $queue ?? 'default', $data), $queue, null,
            function (string $payload): string {
                $this->pushed[] = json_decode($payload, true)['displayName'];

                return (string) count($this->pushed);
            });
    }
}

beforeEach(function (): void {
    $this->tenancy = app(Tenancy::class);
    $this->tenant = Tenant::factory()->create(['slug' => 'acme']);
    $this->member = User::factory()->create();

    $this->tenancy->runAs($this->tenant, function (): void {
        Membership::factory()->owner()->create([
            'tenant_id' => $this->tenant->id,
            'user_id' => $this->member->id,
        ]);
    });

    $this->broker = null;
    $this->pushedDuringRequest = null;

    // A tenant route like any other: it dispatches, then answers with the
    // status the test asks for, so SetTenantContext commits or rolls back.
    Route::middleware(['web', 'auth', 'tenant.resolve', 'tenant.context', 'tenant.member'])
        ->domain('{tenant_slug}.'.config('tenantbase.domain'))
        ->post('/_probe/{connection}/{status}', function (string $connection, int $status) {
            AfterCommitProbeJob::dispatch()->onConnection($connection);
            $this->pushedDuringRequest = $this->broker === null ? null : count($this->broker->pushed);

            return response('', $status);
        });
});

afterEach(function (): void {
    $this->tenancy->deactivate();
});

/**
 * Swap the named connection's driver for the recording broker while keeping
 * the after_commit value config/queue.php gives it.
 */
function recordingBroker(string $connection): RecordingBrokerQueue
{
    $broker = new RecordingBrokerQueue(config("queue.connections.{$connection}.after_commit"));
    Queue::extend('recording-'.$connection, fn () => new class($broker) implements ConnectorInterface
    {
        public function __construct(private RecordingBrokerQueue $broker) {}

        public function connect(array $config): RecordingBrokerQueue
        {
            return $this->broker;
        }
    });
    config(["queue.connections.{$connection}.driver" => 'recording-'.$connection]);

    return $broker;
}

it('hands a job to an external broker only once the tenant transaction commits', function (string $connection): void {
    $this->broker = recordingBroker($connection);

    $this->actingAs($this->member)
        ->post("http://acme.tenantbase.test/_probe/{$connection}/200")
        ->assertOk();

    expect($this->pushedDuringRequest)->toBe(0)
        ->and($this->broker->pushed)->toBe([AfterCommitProbeJob::class]);
})->with(['redis', 'sqs', 'beanstalkd']);

it('never hands a job to an external broker when the request rolls back', function (string $connection): void {
    $this->broker = recordingBroker($connection);

    $this->actingAs($this->member)
        ->post("http://acme.tenantbase.test/_probe/{$connection}/500")
        ->assertStatus(500);

    expect($this->broker->pushed)->toBe([]);
})->with(['redis', 'sqs', 'beanstalkd']);

it('keeps the database queue transactional on the app connection', function (): void {
    $this->actingAs($this->member)
        ->post('http://acme.tenantbase.test/_probe/database/500')
        ->assertStatus(500);

    // The job row was written inside the request transaction and rolled back with it.
    expect(DB::table('jobs')->count())->toBe(0);

    $this->actingAs($this->member)
        ->post('http://acme.tenantbase.test/_probe/database/200')
        ->assertOk();

    expect(DB::table('jobs')->count())->toBe(1);
});

it('defers database jobs only when they go to another connection', function (?string $queueConnection, bool $afterCommit): void {
    $saved = $_SERVER['DB_QUEUE_CONNECTION'] ?? null;
    unset($_SERVER['DB_QUEUE_CONNECTION']);

    if ($queueConnection !== null) {
        $_SERVER['DB_QUEUE_CONNECTION'] = $queueConnection;
    }

    try {
        $config = require config_path('queue.php');
    } finally {
        if ($saved === null) {
            unset($_SERVER['DB_QUEUE_CONNECTION']);
        } else {
            $_SERVER['DB_QUEUE_CONNECTION'] = $saved;
        }
    }

    expect($config['connections']['database']['after_commit'])->toBe($afterCommit)
        ->and($config['connections']['sync'])->not->toHaveKey('after_commit');
})->with([
    'unset' => [null, false],
    'the app connection' => ['pgsql', false],
    'a separate connection' => ['pgsql_queue', true],
]);
