<?php

namespace TenantBase\Tenancy;

use Closure;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use TenantBase\Tenancy\Cache\TenantCacheStore;
use TenantBase\Tenancy\Exceptions\MissingTenantContext;
use Throwable;
use WeakMap;

/**
 * The single activation path for tenant context. The PHP binding and the
 * PostgreSQL setting app.tenant_id are only ever written here, together,
 * inside an open transaction.
 */
class Tenancy
{
    private const TENANT_GUC = 'app.tenant_id';

    private const BYPASS_GUC = 'app.tenancy_bypass';

    private ?Model $tenant = null;

    private bool $bypassing = false;

    /** @var WeakMap<Connection, BypassWriteGuard>|null */
    private ?WeakMap $guards = null;

    public function tenant(): ?Model
    {
        return $this->tenant;
    }

    public function id(): ?int
    {
        return $this->tenant?->getKey();
    }

    public function hasContext(): bool
    {
        return $this->tenant !== null;
    }

    public function bypassing(): bool
    {
        return $this->bypassing;
    }

    /**
     * Bind a tenant to the request and to the database session.
     */
    public function activate(Model $tenant): void
    {
        if ($this->connection()->transactionLevel() === 0) {
            throw MissingTenantContext::outsideTransaction();
        }

        $this->setSetting(self::TENANT_GUC, (string) $tenant->getKey());
        $this->tenant = $tenant;
    }

    /**
     * Clear both halves of the context. Safe to call from a finally block:
     * a lost connection is logged, never rethrown over the original error.
     */
    public function deactivate(): void
    {
        $this->tenant = null;
        $this->resetSetting(self::TENANT_GUC, '');
    }

    public function assertContext(string $subject): void
    {
        if ($this->tenant === null && ! $this->bypassing) {
            throw MissingTenantContext::forQuery($subject);
        }
    }

    /**
     * Run a callback in another tenant's context, restoring the previous one.
     *
     * The callback always runs in its own transaction: a real one when the
     * caller has none (queue workers, artisan), a savepoint otherwise. Either
     * way a failure undoes exactly the callback's writes and the setting it
     * made, and an enclosing transaction stays usable after a database error.
     *
     * The callback sees that one tenant only, even when the caller is inside
     * withoutTenancy() (a landlord loop doing work per tenant): the bypass is
     * lifted for the callback and put back afterwards. Left on, the scope
     * would stay off and the policies would let every tenant's rows through.
     */
    public function runAs(Model $tenant, Closure $callback): mixed
    {
        $previous = $this->tenant;
        $wasBypassing = $this->bypassing;

        try {
            return $this->connection()->transaction(function () use ($tenant, $callback, $wasBypassing): mixed {
                if ($wasBypassing) {
                    $this->setSetting(self::BYPASS_GUC, '');
                    $this->bypassing = false;
                }

                $this->activate($tenant);

                return $callback();
            });
        } finally {
            $this->tenant = $previous;
            $this->bypassing = $wasBypassing;
            $this->resetSetting(self::TENANT_GUC, (string) ($previous?->getKey() ?? ''));

            if ($wasBypassing) {
                $this->resetSetting(self::BYPASS_GUC, '1');
            }
        }
    }

    /**
     * The one sanctioned escape hatch: read across tenants. It is read-only for
     * tenant data, twice over: the bypass policy is FOR SELECT only, and an
     * INSERT, UPDATE, DELETE, TRUNCATE or row lock on a tenant-owned table
     * throws BypassWriteRefused before it is sent, rather than quietly matching
     * nothing. Per-tenant writes from a landlord loop go through runAs(), which
     * lifts the bypass for its callback.
     */
    public function withoutTenancy(string $reason, Closure $callback): mixed
    {
        if (trim($reason) === '') {
            throw new InvalidArgumentException('withoutTenancy() requires a reason.');
        }

        Log::info('tenancy.bypass', ['reason' => $reason, 'tenant_id' => $this->id()]);

        $previous = $this->bypassing;
        $ownsTransaction = $this->connection()->transactionLevel() === 0;
        $this->guardWrites();

        if ($ownsTransaction) {
            $this->connection()->beginTransaction();
        }

        try {
            $this->setSetting(self::BYPASS_GUC, '1');
            $this->bypassing = true;
            $result = $callback();

            if ($ownsTransaction) {
                $this->connection()->commit();
            }

            return $result;
        } catch (Throwable $e) {
            if ($ownsTransaction) {
                $this->connection()->rollBack();
            }

            throw $e;
        } finally {
            $this->bypassing = $previous;

            if (! $ownsTransaction) {
                $this->resetSetting(self::BYPASS_GUC, $previous ? '1' : '');
            }
        }
    }

    /**
     * The active tenant's cache: the given store (the default when null) with
     * every key and lock name prefixed by t{id}:. Tenant data never goes
     * through the unprefixed store, and with no tenant there is no cache to
     * hand out, so a context-less caller fails here rather than sharing keys.
     * The repository stays bound to the tenant active when it was created.
     */
    public function cache(?string $store = null): Repository
    {
        if ($this->tenant === null) {
            throw MissingTenantContext::forQuery('the tenant cache');
        }

        return new CacheRepository(
            new TenantCacheStore(Cache::store($store)->getStore(), 't'.$this->id().':'),
        );
    }

    /**
     * Hook the write guard into the connection once. It checks the flag on
     * every statement, so it costs nothing outside a bypass.
     */
    private function guardWrites(): void
    {
        $connection = $this->connection();

        if (! $connection instanceof Connection) {
            return;
        }

        $this->guards ??= new WeakMap;

        if (isset($this->guards[$connection])) {
            return;
        }

        $guard = $this->guards[$connection] = new BypassWriteGuard($connection);

        $connection->beforeExecuting(function (string $query) use ($guard): void {
            if ($this->bypassing) {
                $guard->check($query);
            }
        });
    }

    /**
     * Parameterized and transaction scoped. SET LOCAL takes no bind
     * parameters, so set_config with is_local => true is the only safe form.
     */
    private function setSetting(string $name, string $value): void
    {
        $this->connection()->select('select set_config(?, ?, true)', [$name, $value]);
    }

    /**
     * Cleanup that runs in finally blocks. A dropped or aborted transaction has
     * already discarded the setting, so failing here is not an error worth
     * masking the exception that caused it.
     */
    private function resetSetting(string $name, string $value): void
    {
        try {
            if ($this->connection()->transactionLevel() > 0) {
                $this->setSetting($name, $value);
            }
        } catch (QueryException $e) {
            Log::warning('tenancy.context_missing', [
                'reason' => "could not reset {$name}",
                'exception' => $e::class,
            ]);
        }
    }

    private function connection(): ConnectionInterface
    {
        return DB::connection();
    }
}
