<?php

use App\Models\Project;
use App\Models\Tenant;
use Illuminate\Console\Command;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Console\ClosureCommand;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use TenantBase\Tenancy\Tenancy;

beforeEach(function (): void {
    $this->tenancy = app(Tenancy::class);
    $this->tenant = Tenant::factory()->create(['slug' => 'acme']);

    // A stand-in for an operator task: it reports the context it sees, writes
    // a project, and exits with whatever code it is told to.
    app(Kernel::class)->registerCommand(new ClosureCommand(
        'test:probe {name} {--exit=0} {--explode}',
        function (): int {
            $tenancy = app(Tenancy::class);
            $setting = DB::selectOne("select current_setting('app.tenant_id', true) as value")->value;

            $this->line("context {$tenancy->id()} setting {$setting}");
            Project::create(['name' => $this->argument('name')]);

            if ($this->option('explode')) {
                throw new RuntimeException('probe exploded');
            }

            return (int) $this->option('exit');
        },
    ));
});

afterEach(function (): void {
    $this->tenancy->deactivate();
});

function projectNames(Tenant $tenant): array
{
    return app(Tenancy::class)->runAs($tenant, fn (): array => Project::query()->pluck('name')->all());
}

it('runs the wrapped command inside the tenant context', function (): void {
    Log::spy();
    $id = $this->tenant->id;

    $this->artisan('tenant:run', ['tenant' => 'acme', 'wrapped' => ['test:probe', 'Apollo']])
        ->expectsOutput("Running [test:probe Apollo] as tenant acme (id {$id})...")
        ->expectsOutput("context {$id} setting {$id}")
        ->assertSuccessful();

    expect(projectNames($this->tenant))->toBe(['Apollo'])
        ->and($this->tenancy->hasContext())->toBeFalse();
    Log::shouldHaveReceived('info')
        ->with('tenant.run', ['tenant_id' => $id, 'command' => 'test:probe', 'forced' => false, 'exit_code' => 0])
        ->once();
});

it('addresses the tenant by id and hands options to the wrapped command', function (): void {
    $this->artisan('tenant:run', [
        'tenant' => (string) $this->tenant->id,
        'wrapped' => ['test:probe', 'Zephyr', '--exit=0'],
    ])->assertSuccessful();

    expect(projectNames($this->tenant))->toBe(['Zephyr']);
});

it('rolls back and passes the exit code through when the wrapped command fails', function (): void {
    Log::spy();

    $this->artisan('tenant:run', ['tenant' => 'acme', 'wrapped' => ['test:probe', 'Apollo', '--exit=3']])
        ->assertExitCode(3);

    expect(projectNames($this->tenant))->toBe([]);
    Log::shouldHaveReceived('warning')
        ->with('tenant.run_failed', Mockery::on(fn (array $context): bool => $context['exit_code'] === 3))
        ->once();
});

it('rolls back and rethrows when the wrapped command throws', function (): void {
    expect(fn () => $this->artisan('tenant:run', [
        'tenant' => 'acme',
        'wrapped' => ['test:probe', 'Apollo', '--explode'],
    ])->run())->toThrow(RuntimeException::class, 'probe exploded');

    expect(projectNames($this->tenant))->toBe([])
        ->and($this->tenancy->hasContext())->toBeFalse();
});

it('keeps each tenant to its own rows', function (): void {
    $other = Tenant::factory()->create(['slug' => 'globex']);

    $this->artisan('tenant:run', ['tenant' => 'acme', 'wrapped' => ['test:probe', 'Apollo']])->assertSuccessful();
    $this->artisan('tenant:run', ['tenant' => 'globex', 'wrapped' => ['test:probe', 'Gemini']])->assertSuccessful();

    expect(projectNames($this->tenant))->toBe(['Apollo'])
        ->and(projectNames($other))->toBe(['Gemini']);
});

it('refuses a suspended tenant unless forced', function (): void {
    $this->tenant->forceFill(['suspended_at' => now()])->save();

    $this->artisan('tenant:run', ['tenant' => 'acme', 'wrapped' => ['test:probe', 'Apollo']])
        ->expectsOutputToContain('is suspended. Pass --force')
        ->assertFailed();
    expect(projectNames($this->tenant))->toBe([]);

    $this->artisan('tenant:run', ['tenant' => 'acme', 'wrapped' => ['test:probe', 'Apollo'], '--force' => true])
        ->assertSuccessful();
    expect(projectNames($this->tenant))->toBe(['Apollo']);
});

it('fails before running anything on bad input', function (array $input, string $message): void {
    $this->artisan('tenant:run', $input)
        ->expectsOutputToContain($message)
        ->assertExitCode(Command::FAILURE);

    expect(projectNames($this->tenant))->toBe([]);
})->with([
    'unknown tenant' => [['tenant' => 'nope', 'wrapped' => ['test:probe', 'Apollo']], 'No tenant matches [nope].'],
    'unknown command' => [['tenant' => 'acme', 'wrapped' => ['no:such-command']], 'The command [no:such-command] does not exist.'],
    'itself' => [['tenant' => 'acme', 'wrapped' => ['tenant:run', 'acme', 'test:probe', 'x']], 'tenant:run cannot wrap itself.'],
]);

it('explains the double dash when wrapped options reach tenant:run', function (): void {
    expect(fn () => $this->artisan('tenant:run acme test:probe Apollo --exit=3')->run())
        ->toThrow(Symfony\Component\Console\Exception\RuntimeException::class, 'Put the wrapped command after a double dash');

    $this->artisan('tenant:run acme -- test:probe Apollo --exit=3')->assertExitCode(3);
});
