<?php

namespace TenantBase\Tenancy\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Console\Exception\RuntimeException as ConsoleInputException;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use TenantBase\Tenancy\Console\Concerns\FindsTenant;
use TenantBase\Tenancy\Tenancy;
use Throwable;

/**
 * Runs any artisan command inside one tenant's context: one transaction for
 * the whole run, app.tenant_id set, the Eloquent scope active. The wrapped
 * command commits only when it exits 0.
 */
class RunInTenantCommand extends Command
{
    use FindsTenant;

    protected $signature = 'tenant:run
        {tenant : Slug or id of the tenant}
        {wrapped* : The artisan command to run, followed by its own arguments}
        {--force : Run even when the tenant is suspended}';

    protected $description = 'Run an artisan command inside a tenant context';

    protected $help = <<<'HELP'
        Put the wrapped command after a double dash whenever it takes options, so
        they reach that command instead of tenant:run:

          php artisan tenant:run acme -- db:seed --class=DemoSeeder
          php artisan tenant:run --force acme -- app:export --format=csv

        The run shares one transaction. A non-zero exit code or an exception
        rolls back everything the wrapped command wrote, and the exit code is
        passed through.
        HELP;

    private bool $handling = false;

    /**
     * Without the double dash, the wrapped command's options are parsed as
     * options of tenant:run and rejected before handle() runs. Say how to fix
     * it instead of only naming the option.
     */
    public function run(InputInterface $input, OutputInterface $output): int
    {
        $this->handling = false;

        try {
            return parent::run($input, $output);
        } catch (ConsoleInputException $e) {
            if ($this->handling) {
                throw $e;
            }

            throw new ConsoleInputException(
                $e->getMessage().' Put the wrapped command after a double dash: '.
                'php artisan tenant:run <tenant> -- <command> [options]',
            );
        }
    }

    public function handle(Tenancy $tenancy): int
    {
        $this->handling = true;

        $tenant = $this->findTenant((string) $this->argument('tenant'));

        if ($tenant === null) {
            return $this->reportFailure("No tenant matches [{$this->argument('tenant')}].");
        }

        /** @var list<string> $tokens */
        $tokens = array_values(array_map('strval', (array) $this->argument('wrapped')));
        $name = $tokens[0];
        $application = $this->getApplication();

        if ($name === $this->getName()) {
            return $this->reportFailure('tenant:run cannot wrap itself.');
        }

        if ($application === null || ! $application->has($name)) {
            return $this->reportFailure("The command [{$name}] does not exist.");
        }

        if ($tenant->getAttribute('suspended_at') !== null && ! $this->option('force')) {
            return $this->reportFailure(sprintf(
                'Tenant %s is suspended. Pass --force to run against it anyway.',
                $this->describeTenant($tenant),
            ));
        }

        $this->line(sprintf('Running [%s] as tenant %s...', implode(' ', $tokens), $this->describeTenant($tenant)));

        // Only the command name is logged: arguments may carry secrets.
        $context = ['tenant_id' => $tenant->getKey(), 'command' => $name, 'forced' => (bool) $this->option('force')];

        try {
            $exitCode = $tenancy->runAs($tenant, function () use ($application, $tokens): int {
                $exitCode = $application->run(new ArgvInput(['artisan', ...$tokens]), $this->output);

                if ($exitCode !== self::SUCCESS) {
                    throw new WrappedCommandFailed($exitCode);
                }

                return $exitCode;
            });
        } catch (WrappedCommandFailed $e) {
            Log::warning('tenant.run_failed', $context + ['exit_code' => $e->exitCode]);

            return $e->exitCode;
        } catch (Throwable $e) {
            Log::error('tenant.run_failed', $context + ['exception' => $e::class]);

            throw $e;
        }

        Log::info('tenant.run', $context + ['exit_code' => $exitCode]);

        return $exitCode;
    }
}
