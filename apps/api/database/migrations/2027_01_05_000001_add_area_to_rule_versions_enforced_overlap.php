<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * `EXCLUDE` vynucených dohod bere v úvahu oblast (`params.area`, #260): zakladatel 22. 11. 2026 „Ano, vedle sebe“,
 * zákazy různých oblastí na stejném rozsahu platí vedle sebe, stejné oblasti se dál nepřekrývají. Oblast čte funkce
 * `rule_version_area()` (dohoda bez oblasti = prázdný text), aby ji zápis dohod (`RuleRecords`) porovnal stejně jako
 * databáze. Druh, který oblast nemá, se chová jako dosud. Data ani backfill nejsou.
 */
return new class extends Migration
{
    /** Druhy vynucené kódem (ADR 0044); moduly s `enforced()` hlídá `RulesSchemaTest`. */
    private const string ENFORCED = "('never_initiate', 'autonomy', 'initiation_window', 'briefing_time')";

    public function up(): void
    {
        DB::statement(<<<'SQL'
            create function rule_version_area(params jsonb) returns text
            language sql immutable parallel safe
            return coalesce(params ->> 'area', '')
            SQL);
        DB::statement('alter table rule_versions drop constraint rule_versions_enforced_overlap');
        DB::statement('alter table rule_versions add constraint rule_versions_enforced_overlap exclude using gist (company_id with =, kind with =, scope_type with =, scope_id with =, rule_version_area(params) with =, valid_during with &&) where (kind in '.self::ENFORCED.')');
    }

    public function down(): void
    {
        DB::statement('alter table rule_versions drop constraint rule_versions_enforced_overlap');
        DB::statement('alter table rule_versions add constraint rule_versions_enforced_overlap exclude using gist (company_id with =, kind with =, scope_type with =, scope_id with =, valid_during with &&) where (kind in '.self::ENFORCED.')');
        DB::statement('drop function rule_version_area(jsonb)');
    }
};
