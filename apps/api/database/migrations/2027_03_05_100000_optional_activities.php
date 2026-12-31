<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Dohoda o činnosti `activity` (ADR 0051, #2538): druh vynucený kódem, proto patří do `EXCLUDE` jako ostatní. Bez dohody je
 * činnost vypnutá, takže firma, která existuje dřív než činnost, dostane výchozí „Podklady pro účetní chystej každý měsíc.“
 * za nejstaršího aktivního vlastníka, jako by ji zapsala registrace. Jen kde žádná verze dohody o té činnosti nikdy nebyla:
 * ukončenou ani vypnutou dohodu migrace neobnoví a druhý běh nic nepřidá.
 */
return new class extends Migration
{
    /** Druhy vynucené kódem před touto migrací; moduly s `enforced()` hlídá `RulesSchemaTest`. */
    private const string BEFORE = "'never_initiate', 'autonomy', 'initiation_window', 'briefing_time', 'customer_replies', 'weekend_reminders', 'notify'";

    private const array TABLES = ['companies', 'memberships', 'rules', 'rule_versions'];

    public function up(): void
    {
        $this->enforce(self::BEFORE.", 'activity'");
        // Vynucené RLS by vlastníkovi tabulek bez firmy v kontextu neukázalo žádný řádek.
        $this->forceRls(false);
        DB::statement(<<<'SQL'
            with missing as materialized (
                select c.id as company_id, owner.user_id, gen_random_uuid() as rule_id
                from companies c
                cross join lateral (
                    select m.user_id from memberships m
                    where m.company_id = c.id and m.role = 'owner' and m.state = 'active'
                    order by m.created_at, m.id limit 1
                ) as owner
                where not exists (select 1 from rule_versions v where v.company_id = c.id and v.kind = 'activity' and v.params->>'topic' = 'accountant_pack')
            ), added as (
                insert into rules (id, company_id, state, version, created_at, updated_at)
                select rule_id, company_id, 'active', 1, now(), now() from missing
            )
            insert into rule_versions (id, company_id, rule_id, kind, params, scope_type, scope_id, canonical_sentence, origin, confirmed_by, confirmed_at, created_at, updated_at, valid_during)
            select gen_random_uuid(), company_id, rule_id, 'activity', '{"topic": "accountant_pack", "enabled": true}', 'company', company_id::text,
                'Podklady pro účetní chystej každý měsíc.', 'default', user_id, now(), now(), now(), tstzrange(now(), null)
            from missing
            SQL);
        $this->forceRls(true);
    }

    /** Dohody o činnostech zanikají, starý kód druh nezná; kartu, která na některou odkazuje, cizí klíč smazat nedovolí a návrat se zastaví. */
    public function down(): void
    {
        $this->forceRls(false);
        DB::statement('alter table rule_versions disable trigger user');
        DB::statement('alter table rules disable trigger user');
        DB::statement("create temporary table activity_rules on commit drop as select distinct rule_id from rule_versions where kind = 'activity'");
        DB::statement("delete from rule_versions where kind = 'activity'");
        DB::statement('delete from rules where id in (select rule_id from activity_rules)');
        DB::statement('alter table rules enable trigger user');
        DB::statement('alter table rule_versions enable trigger user');
        $this->forceRls(true);
        $this->enforce(self::BEFORE);
    }

    private function forceRls(bool $force): void
    {
        foreach (self::TABLES as $table) {
            DB::statement("alter table {$table} ".($force ? '' : 'no ').'force row level security');
        }
    }

    private function enforce(string $kinds): void
    {
        DB::statement('alter table rule_versions drop constraint rule_versions_enforced_overlap');
        DB::statement("alter table rule_versions add constraint rule_versions_enforced_overlap exclude using gist (company_id with =, kind with =, scope_type with =, scope_id with =, rule_version_topic(params) with =, valid_during with &&) where (kind in ({$kinds}))");
    }
};
