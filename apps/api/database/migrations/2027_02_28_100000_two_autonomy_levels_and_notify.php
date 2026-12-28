<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Dvě úrovně samostatnosti a dohoda o komunikaci `notify` (ADR 0051, oddíl Převod `alone`, #2537).
 *
 * - `notify` je druh vynucený kódem, proto patří do `EXCLUDE` jako ostatní.
 * - Úroveň `do_and_tell` se jmenuje `act` a její věta končí „jednej sama.“; `alone` je taky `act`.
 * - Co `alone` říkala navíc (o zprávě zákazníkovi, kterou Bára zahájila sama, nedávat vědět), nese nová dohoda `notify`
 *   `log` se zúžením `initiated_only` na téže oblasti a rozsahu. Ve firmě s aspoň jednou platnou `alone` dostane každá
 *   jiná platná dohoda o samostatnosti výslovné `notify` `alert` s týmž zúžením: bez něj by ji obecnější ticho přebilo.
 *   Nové dohody přebírají původ, potvrzení, podpis i platnost dohody, ze které vznikly: mezi dohodami téhož rozsahu
 *   rozhoduje novější, pořadí se tak zachová, a úkon s podpisem ztiší dál jen to, co řemeslník podepsal (`NotifyJudge`).
 *
 * Verze dohod zamyká trigger, proto se na dobu převodu vypne (vlastník tabulky). Karty s návrhem dohody na staré
 * úrovni, které při převodu čekají, stáhne následující migrace (jejich obsah je podepsaný otiskem, převést nejde).
 */
return new class extends Migration
{
    /** Druhy vynucené kódem před touto migrací; moduly s `enforced()` hlídá `RulesSchemaTest`. */
    private const string BEFORE = "'never_initiate', 'autonomy', 'initiation_window', 'briefing_time', 'customer_replies', 'weekend_reminders'";

    /**
     * Začátek věty zúžené dohody o komunikaci v oblasti až po sloveso, jak ho v době převodu říkají moduly oblastí
     * (`MessageAreas::notifyInitiatedAbout()`; tři vlastní tvary schválil zakladatel 28. 12. 2026).
     */
    private const array ABOUT = [
        'appointments' => 'O zprávách o termínech, které zákazníkům píšeš',
        'money' => 'O zprávách o penězích, které zákazníkům píšeš',
        'invoice_facts' => 'O zprávách o částce, splatnosti a položkách vystavené faktury, které zákazníkům píšeš',
        'messages' => 'O ostatních zprávách, které zákazníkům píšeš',
        'message_receipts' => 'O zprávách o potvrzení přijetí, které zákazníkům píšeš',
        'accountant_pack' => 'O zprávách s podklady, které účetní píšeš',
        'quote_follow_ups' => 'O připomínkách nabídek, které zákazníkům píšeš',
        'papers' => 'O zprávách o dokumentech, které zákazníkům píšeš',
    ];

    /** Totéž u dohody bez oblasti. */
    private const string ABOUT_EVERYTHING = 'O zprávách, které zákazníkům píšeš';

    private const string TOLD = ' jednej sama a dej vědět.';

    private const string ACTS = ' jednej sama.';

    public function up(): void
    {
        $this->enforce(self::BEFORE.", 'notify'");
        $this->acrossCompanies($this->convert(...));
    }

    private function convert(): void
    {
        $about = 'case v.params->>\'topic\''.implode('', array_map(fn (string $area, string $text): string => " when '{$area}' then '{$text}'", array_keys(self::ABOUT), self::ABOUT))." else '".self::ABOUT_EVERYTHING."' end";
        DB::statement(<<<SQL
            with source as materialized (
                select v.*, gen_random_uuid() as twin_rule_id, gen_random_uuid() as twin_id, c.assistant_gender
                from rule_versions v
                join companies c on c.id = v.company_id
                where v.kind = 'autonomy' and v.valid_during @> now()
                    and exists (select 1 from rule_versions a where a.company_id = v.company_id and a.kind = 'autonomy' and a.params->>'level' = 'alone' and a.valid_during @> now())
            ), twin_rules as (
                insert into rules (id, company_id, state, version, created_at, updated_at)
                select twin_rule_id, company_id, 'active', 1, now(), now() from source
            )
            insert into rule_versions (id, company_id, rule_id, kind, params, scope_type, scope_id, canonical_sentence, origin, origin_ref, confirmed_by, confirmed_at, signed_key_fingerprint, created_at, updated_at, valid_during)
            select v.twin_id, v.company_id, v.twin_rule_id, 'notify',
                jsonb_strip_nulls(jsonb_build_object('mode', case when v.params->>'level' = 'alone' then 'log' else 'alert' end, 'topic', v.params->>'topic', 'initiated_only', true)),
                v.scope_type, v.scope_id,
                {$about} || ' ' || case when v.assistant_gender = 'male' then 'sám' else 'sama' end || ', '
                    || case when v.params->>'level' = 'alone' then 'mi nedávej vědět.' else 'mi dávej vědět.' end,
                v.origin, v.origin_ref, v.confirmed_by, v.confirmed_at, v.signed_key_fingerprint, now(), now(), v.valid_during
            from source v
            SQL);
        $this->relevel(
            "params->>'level' in ('do_and_tell', 'alone')",
            "'act'",
            "case when params->>'level' = 'do_and_tell' and right(canonical_sentence, char_length(?)) = ? then left(canonical_sentence, char_length(canonical_sentence) - char_length(?)) || ? else canonical_sentence end",
            [self::TOLD, self::TOLD, self::TOLD, self::ACTS],
        );
    }

    /**
     * Zpět: `act` se zúženým `notify` `log` na téže oblasti a rozsahu je `alone`, ostatní `act` je `do_and_tell`. Dohody
     * `notify` zanikají (starý kód druh nezná), i ty, které řemeslník uzavřel po převodu; kartu, která na některou
     * odkazuje, cizí klíč smazat nedovolí a návrat se zastaví.
     */
    public function down(): void
    {
        $this->acrossCompanies($this->revert(...));
        $this->enforce(self::BEFORE);
    }

    private function revert(): void
    {
        DB::statement('alter table rule_versions disable trigger user');
        DB::update(<<<'SQL'
            update rule_versions v set params = jsonb_set(v.params, '{level}', '"alone"')
            where v.kind = 'autonomy' and v.params->>'level' = 'act' and v.valid_during @> now() and exists (
                select 1 from rule_versions n
                where n.company_id = v.company_id and n.kind = 'notify' and n.scope_type = v.scope_type and n.scope_id = v.scope_id and n.valid_during @> now()
                    and n.params->>'mode' = 'log' and n.params->>'initiated_only' = 'true' and (n.params->>'topic') is not distinct from (v.params->>'topic')
            )
            SQL);
        DB::statement('alter table rule_versions enable trigger user');
        $this->relevel(
            "params->>'level' = 'act'",
            "'do_and_tell'",
            'case when right(canonical_sentence, char_length(?)) = ? then left(canonical_sentence, char_length(canonical_sentence) - char_length(?)) || ? else canonical_sentence end',
            [self::ACTS, self::ACTS, self::ACTS, self::TOLD],
        );
        DB::statement('alter table rule_versions disable trigger user');
        DB::statement('alter table rules disable trigger user');
        DB::statement("create temporary table notify_rules on commit drop as select distinct rule_id from rule_versions where kind = 'notify'");
        DB::statement("delete from rule_versions where kind = 'notify'");
        DB::statement('delete from rules where id in (select rule_id from notify_rules)');
        DB::statement('alter table rules enable trigger user');
        DB::statement('alter table rule_versions enable trigger user');
    }

    /**
     * Převod jde přes všechny firmy najednou: vynucené RLS by vlastníkovi tabulek bez firmy v kontextu neukázalo žádný
     * řádek, proto se na dobu převodu vynucení vypne (v transakci migrace, pod zámkem tabulek).
     */
    private function acrossCompanies(Closure $change): void
    {
        foreach (['companies', 'rules', 'rule_versions'] as $table) {
            DB::statement("alter table {$table} no force row level security");
        }
        $change();
        foreach (['companies', 'rules', 'rule_versions'] as $table) {
            DB::statement("alter table {$table} force row level security");
        }
    }

    /**
     * Přepíše úroveň a větu dohod o samostatnosti, které splní `$where`, ve všech verzích (i ukončených, ať historie
     * nenese úroveň, kterou kód nezná).
     *
     * @param  list<string>  $bindings
     */
    private function relevel(string $where, string $level, string $sentence, array $bindings): void
    {
        DB::statement('alter table rule_versions disable trigger user');
        DB::update("update rule_versions set canonical_sentence = {$sentence}, params = jsonb_set(params, '{level}', to_jsonb({$level}::text)) where kind = 'autonomy' and {$where}", $bindings);
        DB::statement('alter table rule_versions enable trigger user');
    }

    private function enforce(string $kinds): void
    {
        DB::statement('alter table rule_versions drop constraint rule_versions_enforced_overlap');
        DB::statement("alter table rule_versions add constraint rule_versions_enforced_overlap exclude using gist (company_id with =, kind with =, scope_type with =, scope_id with =, rule_version_topic(params) with =, valid_during with &&) where (kind in ({$kinds}))");
    }
};
