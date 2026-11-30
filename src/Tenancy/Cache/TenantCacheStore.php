<?php

namespace TenantBase\Tenancy\Cache;

use BadMethodCallException;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Store;
use LogicException;

/**
 * Wraps any cache store and confines it to one tenant by prefixing every key
 * and lock name. The prefix ends in a colon after the numeric id, so no key of
 * tenant 1 can ever spell a key of tenant 12.
 */
class TenantCacheStore implements LockProvider, Store
{
    public function __construct(private readonly Store $store, private readonly string $prefix) {}

    public function get($key): mixed
    {
        return $this->store->get($this->key($key));
    }

    /**
     * @param  array<int, string>  $keys
     * @return array<string, mixed>
     */
    public function many(array $keys): array
    {
        $values = $this->store->many(array_map($this->key(...), $keys));

        $result = [];
        foreach ($keys as $key) {
            $result[$key] = $values[$this->key($key)] ?? null;
        }

        return $result;
    }

    public function put($key, $value, $seconds): bool
    {
        return $this->store->put($this->key($key), $value, $seconds);
    }

    /**
     * @param  array<string, mixed>  $values
     */
    public function putMany(array $values, $seconds): bool
    {
        $prefixed = [];
        foreach ($values as $key => $value) {
            $prefixed[$this->key((string) $key)] = $value;
        }

        return $this->store->putMany($prefixed, $seconds);
    }

    /**
     * Repository::add() uses this when present, keeping add atomic on stores
     * that support it instead of falling back to get-then-put.
     */
    public function add(string $key, mixed $value, int $seconds): bool
    {
        if (method_exists($this->store, 'add')) {
            return $this->store->add($this->key($key), $value, $seconds);
        }

        // The same non-atomic fallback Repository::add() uses for such stores.
        return $this->get($key) === null && $this->put($key, $value, $seconds);
    }

    public function increment($key, $value = 1): int|bool
    {
        return $this->store->increment($this->key($key), $value);
    }

    public function decrement($key, $value = 1): int|bool
    {
        return $this->store->decrement($this->key($key), $value);
    }

    public function forever($key, $value): bool
    {
        return $this->store->forever($this->key($key), $value);
    }

    public function forget($key): bool
    {
        return $this->store->forget($this->key($key));
    }

    /**
     * Flushing the underlying store would erase every tenant's entries (and
     * the landlord's), so a tenant cache refuses instead of over-deleting.
     */
    public function flush(): bool
    {
        throw new LogicException('A tenant cache cannot be flushed; forget its keys instead.');
    }

    public function getPrefix(): string
    {
        return $this->store->getPrefix().$this->prefix;
    }

    public function lock($name, $seconds = 0, $owner = null): Lock
    {
        return $this->lockProvider()->lock($this->key($name), $seconds, $owner);
    }

    public function restoreLock($name, $owner): Lock
    {
        return $this->lockProvider()->restoreLock($this->key($name), $owner);
    }

    private function key(string $key): string
    {
        return $this->prefix.$key;
    }

    private function lockProvider(): LockProvider
    {
        if (! $this->store instanceof LockProvider) {
            throw new BadMethodCallException('The underlying cache store does not support locks.');
        }

        return $this->store;
    }
}
