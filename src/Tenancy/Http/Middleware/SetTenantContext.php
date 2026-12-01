<?php

namespace TenantBase\Tenancy\Http\Middleware;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;
use TenantBase\Tenancy\Exceptions\MissingTenantContext;
use TenantBase\Tenancy\Tenancy;
use Throwable;

/**
 * Opens the request transaction that gives set_config(..., true) something to
 * live in. The setting dies with the transaction, which is what makes a
 * connection pooler in transaction mode safe here.
 *
 * Only a request that succeeded is committed. Anything else rolls back, so a
 * controller that writes and then fails validation or authorization leaves no
 * partial rows behind.
 */
class SetTenantContext
{
    /**
     * Request attribute set by keepWritesOnClientError().
     */
    public const KEEP_WRITES_ATTRIBUTE = 'tenantbase.keep_writes_on_client_error';

    public function __construct(private readonly Tenancy $tenancy) {}

    /**
     * Opt this request out of the rollback for client errors (4xx statuses and
     * handled validation or authorization failures), for the rare write that
     * must survive a refusal, such as a failed-attempt counter. Server errors
     * still roll back.
     */
    public static function keepWritesOnClientError(Request $request): void
    {
        $request->attributes->set(self::KEEP_WRITES_ATTRIBUTE, true);
    }

    public function handle(Request $request, Closure $next): Response
    {
        $tenant = $request->attributes->get(ResolveTenant::ATTRIBUTE);

        if (! $tenant instanceof Model) {
            throw MissingTenantContext::forQuery('the request pipeline');
        }

        $connection = DB::connection();
        $connection->beginTransaction();

        try {
            $this->tenancy->activate($tenant);

            $response = $next($request);

            if ($this->shouldCommit($request, $response)) {
                $connection->commit();
            } else {
                $connection->rollBack();
            }

            return $response;
        } catch (Throwable $e) {
            $connection->rollBack();

            throw $e;
        } finally {
            $this->tenancy->deactivate();
        }
    }

    /**
     * Laravel's routing pipeline turns an uncaught exception into a response
     * before it reaches this middleware, so the status code alone cannot say
     * whether the action failed: a ValidationException on a form post becomes
     * a 302 back to the form. The handled exception stays attached to the
     * response, and that is the second signal used here.
     */
    private function shouldCommit(Request $request, Response $response): bool
    {
        $status = $response->getStatusCode();

        if ($status >= 500) {
            return false;
        }

        if ($status < 400 && ! $this->carriesException($response)) {
            return true;
        }

        return $request->attributes->get(self::KEEP_WRITES_ATTRIBUTE) === true;
    }

    private function carriesException(Response $response): bool
    {
        // Set by Response::withException() on Illuminate responses; Symfony
        // responses (file downloads, streams) do not declare the property.
        return ($response->exception ?? null) instanceof Throwable;
    }
}
