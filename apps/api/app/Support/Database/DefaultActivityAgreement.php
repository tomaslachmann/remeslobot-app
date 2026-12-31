<?php

namespace App\Support\Database;

use Illuminate\Support\Facades\DB;

/**
 * Pomocník pro migraci, která přidává volitelnou činnost (ADR 0051): bez dohody je vypnutá, takže firmy, které existují dřív
 * než ona, dostanou výchozí dohodu „zapnuto“ za nejstaršího aktivního vlastníka, jako by ji zapsala registrace. Běží pod
 * vlastníkem schématu, který RLS obchází (README), v transakci migrace.
 *
 * Po vydání se nemění: patří k migracím, které ho použily, proto má druh, rozsah i větu doslova a na kódu dohod nezávisí.
 * Nové schéma dohod = nový pomocník. Ve sdílené složce leží právě proto: je to zmrazené SQL pro migrace, ne živé jádro dohod.
 */
final readonly class DefaultActivityAgreement
{
    public function __construct(private string $activity, private string $sentence) {}

    /** Jen kde žádná verze dohody o činnosti nikdy nebyla: ukončenou ani vypnutou neobnoví a druhý běh nic nepřidá. */
    public function write(): void
    {
        DB::statement(<<<'SQL'
            with missing as materialized (
                select c.id as company_id, owner.user_id, gen_random_uuid() as rule_id
                from companies c
                cross join lateral (
                    select m.user_id from memberships m
                    where m.company_id = c.id and m.role = 'owner' and m.state = 'active'
                    order by m.created_at, m.id limit 1
                ) as owner
                where not exists (select 1 from rule_versions v where v.company_id = c.id and v.kind = 'activity' and v.params->>'topic' = ?)
            ), added as (
                insert into rules (id, company_id, state, version, created_at, updated_at)
                select rule_id, company_id, 'active', 1, now(), now() from missing
            )
            insert into rule_versions (id, company_id, rule_id, kind, params, scope_type, scope_id, canonical_sentence, origin, confirmed_by, confirmed_at, created_at, updated_at, valid_during)
            select gen_random_uuid(), company_id, rule_id, 'activity', ?::jsonb, 'company', company_id::text, ?, 'default', user_id, now(), now(), now(), tstzrange(now(), null)
            from missing
            SQL, [$this->activity, json_encode(['topic' => $this->activity, 'enabled' => true], JSON_THROW_ON_ERROR), $this->sentence]);
    }

    /** Smaže i dohody, kterými řemeslník činnost sám vypnul: starý kód ji nezná a nová migrace ji zase zapne. Kartu, která na dohodu odkazuje, cizí klíč smazat nedovolí a návrat se zastaví. */
    public function remove(): void
    {
        DB::statement('alter table rule_versions disable trigger user');
        DB::statement('alter table rules disable trigger user');
        DB::statement("create temporary table removed_activity_rules on commit drop as select distinct rule_id from rule_versions where kind = 'activity' and params->>'topic' = ?", [$this->activity]);
        DB::statement('delete from rule_versions where rule_id in (select rule_id from removed_activity_rules)');
        DB::statement('delete from rules where id in (select rule_id from removed_activity_rules)');
        DB::statement('alter table rules enable trigger user');
        DB::statement('alter table rule_versions enable trigger user');
    }
}
