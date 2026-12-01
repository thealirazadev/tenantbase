<?php

namespace TenantBase\Tenancy;

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Http\Kernel as HttpKernel;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;
use TenantBase\Tenancy\Console\CreateTenantCommand;
use TenantBase\Tenancy\Console\RunInTenantCommand;
use TenantBase\Tenancy\Console\SuspendTenantCommand;
use TenantBase\Tenancy\Console\UnsuspendTenantCommand;
use TenantBase\Tenancy\Http\Middleware\EnsureMembership;
use TenantBase\Tenancy\Http\Middleware\ResolveTenant;
use TenantBase\Tenancy\Http\Middleware\SetTenantContext;
use TenantBase\Tenancy\Jobs\QueueTenancy;

class TenancyServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(Tenancy::class);
        $this->app->singleton(QueueTenancy::class);

        // Stamp tenant jobs on push and reset context between worker jobs.
        $this->callAfterResolving('queue', function (): void {
            $this->app->make(QueueTenancy::class)->register($this->app->make('events'));
        });
    }

    public function boot(Router $router): void
    {
        $router->aliasMiddleware('tenant.resolve', ResolveTenant::class);
        $router->aliasMiddleware('tenant.context', SetTenantContext::class);
        $router->aliasMiddleware('tenant.member', EnsureMembership::class);

        // Route-model binding must run inside the tenant context, or binding a
        // tenant-owned model hits the scope before there is a tenant to scope by.
        $kernel = $this->app->make(Kernel::class);
        if ($kernel instanceof HttpKernel) {
            foreach ([ResolveTenant::class, SetTenantContext::class, EnsureMembership::class] as $middleware) {
                $kernel->addToMiddlewarePriorityBefore(SubstituteBindings::class, $middleware);
            }
        }

        if ($this->app->runningInConsole()) {
            $this->commands([
                CreateTenantCommand::class,
                RunInTenantCommand::class,
                SuspendTenantCommand::class,
                UnsuspendTenantCommand::class,
            ]);
        }
    }
}
