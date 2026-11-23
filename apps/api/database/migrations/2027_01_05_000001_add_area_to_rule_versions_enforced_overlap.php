<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * `EXCLUDE` vynucených dohod bere v úvahu oblast (`params.area`, #260): zakladatel 22. 11. 2026 „Ano, vedle sebe“,
 * zákazy různých oblastí na stejném rozsahu platí vedle sebe, stejné oblasti se dál nepřekrývají. Oblast čte funkce
 * `rule_version_area()` (dohoda bez oblasti = prázdný text), aby ji zápis dohod (`RuleRecords`) porovnal stejně jako
 * databáze. Druh, který oblast nemá, se chová jako dosud. Data ani backfill nejsou.
 *
 * `down()` vrátí omezení bez oblasti: když už vedle sebe platí dohody různých oblastí na stejném rozsahu, nejde to
 * a migrace se zastaví s chybou, která to řekne (review #1406 L2); takové dohody je třeba nejdřív ukončit.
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
        $overlapping = DB::scalar(<<<'SQL'
            select exists (
                select 1 from rule_versions a join rule_versions b
                    on a.company_id = b.company_id and a.kind = b.kind and a.scope_type = b.scope_type and a.scope_id = b.scope_id and a.id < b.id
                where a.valid_during && b.valid_during
            SQL.' and a.kind in '.self::ENFORCED.')');
        if ($overlapping === true) {
            throw new RuntimeException('Vynucené dohody různých oblastí na stejném rozsahu platí vedle sebe; omezení bez oblasti je nepustí. Nejdřív je ukonči.');
        }
        DB::statement('alter table rule_versions drop constraint rule_versions_enforced_overlap');
        DB::statement('alter table rule_versions add constraint rule_versions_enforced_overlap exclude using gist (company_id with =, kind with =, scope_type with =, scope_id with =, valid_during with &&) where (kind in '.self::ENFORCED.')');
        DB::statement('drop function rule_version_area(jsonb)');
    }
};
