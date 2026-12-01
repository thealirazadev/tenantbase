<?php

namespace TenantBase\Tenancy\View;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\ServiceProvider;
use Illuminate\View\Factory;

/**
 * ResolveTenant and EnsureMembership hand the tenant and the member's role to
 * every view through View::share(). That writes to the view factory, which is
 * a process-wide singleton: under Octane, or in any worker that handles more
 * than one request or job, the next unit of work would start with the last
 * tenant's data already in scope. Shared tenant data lives exactly as long as
 * the request that resolved it, so it is cleared at each boundary.
 */
class SharedViewDataServiceProvider extends ServiceProvider
{
    /** The view variables the tenant middleware share. */
    public const KEYS = ['tenant', 'role'];

    public function boot(Dispatcher $events): void
    {
        $events->listen(RequestHandled::class, function (): void {
            $this->forget();
        });

        // The sync driver runs a job inside the request that dispatched it,
        // whose views may still render; only a real worker starts afresh.
        $events->listen(JobProcessing::class, function (JobProcessing $event): void {
            if ($event->connectionName !== 'sync') {
                $this->forget();
            }
        });
    }

    /**
     * The factory keeps no way to unset a shared key, so each one is set back
     * to null: @isset() is false again and nothing of the tenant stays reachable.
     */
    public function forget(): void
    {
        if (! $this->app->resolved('view')) {
            return;
        }

        $views = $this->app->make('view');

        if (! $views instanceof Factory) {
            return;
        }

        foreach (self::KEYS as $key) {
            if ($views->shared($key) !== null) {
                $views->share($key, null);
            }
        }
    }
}
