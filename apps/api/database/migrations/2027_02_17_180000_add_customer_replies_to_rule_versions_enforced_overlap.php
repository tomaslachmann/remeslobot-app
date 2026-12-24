<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Dohoda o Bářiných odpovědích zákazníkům (`customer_replies`, #1446) je vynucená kódem: na stejném rozsahu platí nejvýš
 * jedna verze, stejně jako u ostatních vynucených druhů (`EXCLUDE` z 2027_01_05_000001). Data ani backfill nejsou.
 */
return new class extends Migration
{
    /** Druhy vynucené kódem (ADR 0044) před touto migrací; moduly s `enforced()` hlídá `RulesSchemaTest`. */
    private const string BEFORE = "'never_initiate', 'autonomy', 'initiation_window', 'briefing_time'";

    public function up(): void
    {
        $this->enforce(self::BEFORE.", 'customer_replies'");
    }

    public function down(): void
    {
        $this->enforce(self::BEFORE);
    }

    private function enforce(string $kinds): void
    {
        DB::statement('alter table rule_versions drop constraint rule_versions_enforced_overlap');
        DB::statement("alter table rule_versions add constraint rule_versions_enforced_overlap exclude using gist (company_id with =, kind with =, scope_type with =, scope_id with =, rule_version_topic(params) with =, valid_during with &&) where (kind in ({$kinds}))");
    }
};
