<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Tenant-owned table holding the live plan gauges. The row-level security
     * block below is the canonical one from docs/architecture.md, inlined
     * verbatim so that editing a shared helper can never change what this
     * applied migration did.
     */
    public function up(): void
    {
        Schema::create('usage_counters', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('resource');
            $table->bigInteger('value')->default(0);

            $table->unique(['tenant_id', 'resource']);
        });

        DB::statement('ALTER TABLE usage_counters ADD CONSTRAINT usage_counters_value_non_negative CHECK (value >= 0)');

        DB::statement('ALTER TABLE usage_counters ENABLE ROW LEVEL SECURITY');
        DB::statement('ALTER TABLE usage_counters FORCE ROW LEVEL SECURITY');
        DB::statement(<<<'SQL'
            CREATE POLICY tenant_isolation ON usage_counters
                USING (
                    tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::bigint
                    OR current_setting('app.tenancy_bypass', true) = '1'
                )
                WITH CHECK (
                    tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::bigint
                )
            SQL);

        $this->backfill();
    }

    public function down(): void
    {
        Schema::dropIfExists('usage_counters');
    }

    /**
     * Tenants that existed before this table need their counters, or the
     * guarded increment would find no row and refuse every new project. Each
     * tenant is counted under its own context, so the inserts pass WITH CHECK
     * and the counts see only that tenant's rows. The gauge-to-table mapping is
     * written out here on purpose: it is what this migration did, whatever
     * the config says later.
     */
    private function backfill(): void
    {
        DB::transaction(function (): void {
            foreach (DB::table('tenants')->orderBy('id')->pluck('id') as $tenantId) {
                DB::select("select set_config('app.tenant_id', ?, true)", [(string) $tenantId]);

                DB::insert(
                    "insert into usage_counters (tenant_id, resource, value)
                     select ?::bigint, 'projects', count(*) from projects
                     union all
                     select ?::bigint, 'members', count(*) from memberships",
                    [$tenantId, $tenantId],
                );
            }

            DB::select("select set_config('app.tenant_id', '', true)");
        });
    }
};
