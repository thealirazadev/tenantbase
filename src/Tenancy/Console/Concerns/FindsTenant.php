<?php

namespace TenantBase\Tenancy\Console\Concerns;

use Illuminate\Database\Eloquent\Model;

/**
 * Operator commands address a tenant by slug or by id. The tenants table is a
 * landlord table, so the lookup needs no tenant context.
 */
trait FindsTenant
{
    /**
     * An exact slug match wins over an id: a purely numeric slug such as
     * "2024" is a valid label and must stay reachable by name.
     */
    protected function findTenant(string $key): ?Model
    {
        $key = trim($key);

        if ($key === '') {
            return null;
        }

        $query = $this->tenantModel()->newQuery();

        $tenant = (clone $query)->where('slug', strtolower($key))->first();

        if ($tenant === null && ctype_digit($key) && strlen($key) <= 18) {
            $tenant = (clone $query)->whereKey((int) $key)->first();
        }

        return $tenant;
    }

    protected function describeTenant(Model $tenant): string
    {
        return sprintf('%s (id %d)', $tenant->getAttribute('slug'), $tenant->getKey());
    }

    /**
     * @param  array<int, string>|string  $messages
     */
    protected function reportFailure(array|string $messages): int
    {
        foreach ((array) $messages as $message) {
            $this->output->getErrorStyle()->writeln("<error>{$message}</error>");
        }

        return self::FAILURE;
    }

    private function tenantModel(): Model
    {
        /** @var class-string<Model> $class */
        $class = config('tenantbase.models.tenant');

        return new $class;
    }
}
