<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * The tables this migration found carrying the original tenant_isolation
     * policy. Written out on purpose: it is what this migration changed,
     * whatever tables exist later.
     */
    private const TABLES = ['memberships', 'projects', 'usage_counters'];

    /**
     * The original policy put the bypass in its USING clause, which governs
     * SELECT, UPDATE and DELETE alike. WITH CHECK kept INSERT and UPDATE to the
     * active tenant, but DELETE has no WITH CHECK, so an unscoped delete inside
     * withoutTenancy() removed every tenant's rows. The bypass now lives in a
     * policy of its own that applies to SELECT only, and tenant_isolation
     * no longer mentions it: every write is confined to the active tenant.
     */
    public function up(): void
    {
        foreach (self::TABLES as $table) {
            DB::statement(<<<SQL
                ALTER POLICY tenant_isolation ON {$table}
                    USING (
                        tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::bigint
                    )
                    WITH CHECK (
                        tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::bigint
                    )
                SQL);

            DB::statement(<<<SQL
                CREATE POLICY tenancy_bypass_read ON {$table}
                    FOR SELECT
                    USING (current_setting('app.tenancy_bypass', true) = '1')
                SQL);
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $table) {
            DB::statement("DROP POLICY tenancy_bypass_read ON {$table}");

            DB::statement(<<<SQL
                ALTER POLICY tenant_isolation ON {$table}
                    USING (
                        tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::bigint
                        OR current_setting('app.tenancy_bypass', true) = '1'
                    )
                    WITH CHECK (
                        tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::bigint
                    )
                SQL);
        }
    }
};
