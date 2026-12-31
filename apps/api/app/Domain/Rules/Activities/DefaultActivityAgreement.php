<?php

namespace App\Domain\Rules\Activities;

use App\Domain\Rules\Kinds\Activity\ActivityKind;
use App\Domain\Rules\Scopes\Company\CompanyScopeType;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * Pomocník pro migraci, která přidává volitelnou činnost (ADR 0051): bez dohody je vypnutá, takže firmy, které existují dřív
 * než ona, dostanou výchozí dohodu „zapnuto“ za nejstaršího aktivního vlastníka, jako by ji zapsala registrace. Větu dává
 * migrace, ne modul: pozdější změna znění nesmí změnit, co zapsala. Běží pod vlastníkem schématu v transakci migrace.
 */
final readonly class DefaultActivityAgreement
{
    private const array TABLES = ['companies', 'memberships', 'rules', 'rule_versions'];

    public function __construct(private string $activity, private string $sentence) {}

    /** Jen kde žádná verze dohody o činnosti nikdy nebyla: ukončenou ani vypnutou neobnoví a druhý běh nic nepřidá. */
    public function write(): void
    {
        $this->withoutForcedRls(fn () => DB::statement(<<<'SQL'
            with missing as materialized (
                select c.id as company_id, owner.user_id, gen_random_uuid() as rule_id
                from companies c
                cross join lateral (
                    select m.user_id from memberships m
                    where m.company_id = c.id and m.role = 'owner' and m.state = 'active'
                    order by m.created_at, m.id limit 1
                ) as owner
                where not exists (select 1 from rule_versions v where v.company_id = c.id and v.kind = ? and v.params->>'topic' = ?)
            ), added as (
                insert into rules (id, company_id, state, version, created_at, updated_at)
                select rule_id, company_id, 'active', 1, now(), now() from missing
            )
            insert into rule_versions (id, company_id, rule_id, kind, params, scope_type, scope_id, canonical_sentence, origin, confirmed_by, confirmed_at, created_at, updated_at, valid_during)
            select gen_random_uuid(), company_id, rule_id, ?, ?::jsonb, ?, company_id::text, ?, 'default', user_id, now(), now(), now(), tstzrange(now(), null)
            from missing
            SQL, [ActivityKind::NAME, $this->activity, ActivityKind::NAME, json_encode(['topic' => $this->activity, 'enabled' => true], JSON_THROW_ON_ERROR), CompanyScopeType::NAME, $this->sentence]));
    }

    /** Návrat: starý kód činnost nezná. Kartu, která na dohodu odkazuje, cizí klíč smazat nedovolí a návrat se zastaví. */
    public function remove(): void
    {
        $this->withoutForcedRls(function (): void {
            DB::statement('alter table rule_versions disable trigger user');
            DB::statement('alter table rules disable trigger user');
            DB::statement("create temporary table removed_activity_rules on commit drop as select distinct rule_id from rule_versions where kind = ? and params->>'topic' = ?", [ActivityKind::NAME, $this->activity]);
            DB::statement('delete from rule_versions where rule_id in (select rule_id from removed_activity_rules)');
            DB::statement('delete from rules where id in (select rule_id from removed_activity_rules)');
            DB::statement('alter table rules enable trigger user');
            DB::statement('alter table rule_versions enable trigger user');
        });
    }

    /** Vynucené RLS by vlastníkovi tabulek bez firmy v kontextu neukázalo žádný řádek. */
    private function withoutForcedRls(Closure $work): void
    {
        foreach (self::TABLES as $table) {
            DB::statement("alter table {$table} no force row level security");
        }
        $work();
        foreach (self::TABLES as $table) {
            DB::statement("alter table {$table} force row level security");
        }
    }
}
