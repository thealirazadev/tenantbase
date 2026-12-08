<?php

namespace TenantBase\Tenancy;

use Illuminate\Database\Connection;
use TenantBase\Tenancy\Exceptions\BypassWriteRefused;

/**
 * Refuses writes and row locks on tenant-owned tables while withoutTenancy()
 * is active, before the statement reaches the database.
 *
 * The database already keeps such a statement away from other tenants: the
 * bypass policy is FOR SELECT only. But it does so silently. An UPDATE or a
 * SELECT ... FOR UPDATE on another tenant's row matches nothing, a DELETE
 * removes only the active tenant's rows, and the caller carries on as if the
 * statement had worked. This guard turns those statements into an exception.
 *
 * Tenant-owned means row-level security is enabled on the table, read from the
 * catalog once per connection. Landlord tables (tenants, users, sessions, the
 * cache, the queue) stay writable inside the bypass. Statements sent around
 * Laravel's connection (raw PDO) are not seen here; the policies still hold
 * for those.
 */
class BypassWriteGuard
{
    private const WRITE = '/\b(insert\s+into|update|delete\s+from|merge\s+into)\s+(?:only\s+)?((?:"[^"]+"|\w+)(?:\s*\.\s*(?:"[^"]+"|\w+))?)/';

    private const TRUNCATE = '/\btruncate\s+(?:table\s+)?(?:only\s+)?([^;]+)/';

    private const LOCK = '/\bfor\s+(?:no\s+key\s+update|update|key\s+share|share)\b/';

    private const IDENTIFIER = '/"([^"]+)"|\b([a-z_]\w*)\b/';

    /** @var array<string, true>|null */
    private ?array $tables = null;

    private bool $loading = false;

    public function __construct(private readonly Connection $connection) {}

    /**
     * @throws BypassWriteRefused
     */
    public function check(string $sql): void
    {
        if ($this->loading || $this->connection->pretending()) {
            return;
        }

        $sql = strtolower((string) preg_replace("/'(?:[^']|'')*'/", "''", $sql));
        $tables = $this->tenantTables();

        preg_match_all(self::WRITE, $sql, $writes, PREG_SET_ORDER);

        foreach ($writes as [, $action, $target]) {
            $table = $this->tableName($target);

            if (isset($tables[$table])) {
                throw BypassWriteRefused::for((string) preg_replace('/\s+/', ' ', $action), $table);
            }
        }

        if (preg_match(self::TRUNCATE, $sql, $truncate) === 1) {
            foreach (explode(',', $truncate[1]) as $target) {
                $table = $this->tableName(trim((string) preg_replace('/\s+(restart|continue|cascade|restrict)\b.*$/', '', trim($target))));

                if (isset($tables[$table])) {
                    throw BypassWriteRefused::for('truncate', $table);
                }
            }
        }

        if (preg_match(self::LOCK, $sql) === 1) {
            preg_match_all(self::IDENTIFIER, $sql, $identifiers, PREG_SET_ORDER);

            foreach ($identifiers as $match) {
                $table = $match[1] !== '' ? $match[1] : ($match[2] ?? '');

                if (isset($tables[$table])) {
                    throw BypassWriteRefused::for('lock rows of', $table);
                }
            }
        }
    }

    /**
     * The last part of a possibly schema-qualified, possibly quoted name.
     */
    private function tableName(string $target): string
    {
        $parts = explode('.', $target);

        return trim(trim(end($parts)), '"');
    }

    /**
     * @return array<string, true>
     */
    private function tenantTables(): array
    {
        if ($this->tables !== null) {
            return $this->tables;
        }

        $this->loading = true;

        try {
            $names = array_column($this->connection->select(
                'select c.relname from pg_class c
                 join pg_namespace n on n.oid = c.relnamespace
                 where c.relrowsecurity and c.relkind in (\'r\', \'p\')
                   and n.nspname = any (current_schemas(false))'
            ), 'relname');
        } finally {
            $this->loading = false;
        }

        return $this->tables = array_fill_keys(array_map('strtolower', $names), true);
    }
}
