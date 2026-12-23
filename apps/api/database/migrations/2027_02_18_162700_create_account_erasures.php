<?php

use App\Support\Tenancy\Roles;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Výmaz účtu po ochranné lhůtě (#1627, ADR 0040): smaže uživatele a s ním firmu, ve které nikdo další není, i doklady
 * (zakladatel 25. 11. 2026: „30 dní, pak vše“).
 *
 * Maže úzká funkce s právy vlastníka, kterou smí spustit jen retenční role. Tabulky si najde v katalogu, takže platí
 * i pro tabulky, které teprve přibudou, a jeden příkaz je smaže všechny: cizí klíče se kontrolují až na jeho konci,
 * takže na pořadí nezáleží a polovičatý stav nevznikne. Zůstává jen `erasure_ledger` a záznam o výmazu účtu.
 *
 * Neměnnost vystavených dokladů, plateb, nabídek a protokolů drží triggery i proti vlastníkovi. Pro přihlášenou
 * retenční roli se nespustí; sama na tabulkách práva nemá, dostane se k nim jen touhle funkcí. Nový trigger, který
 * brání mazání řádků, potřebuje stejnou podmínku (hlídá `EraseAccountTest`).
 */
return new class extends Migration
{
    private const string GUARD = "session_user <> '".Roles::RETENTION."'";

    public function up(): void
    {
        Roles::assertMigratable(DB::connection(), 'account_erasures', [Roles::APP, Roles::RETENTION]);
        $grammar = DB::getQueryGrammar();
        [$app, $retention] = [$grammar->wrap(Roles::APP), $grammar->wrap(Roles::RETENTION)];

        // Jen ID a časy. Bez cizích klíčů: záznam účet i firmu přežívá.
        Schema::create('account_erasures', function (Blueprint $table): void {
            $table->uuid('account_id')->primary();
            $table->timestampTz('erased_at');
            $table->timestampTz('files_erased_at')->nullable();
        });
        DB::statement("alter table account_erasures add column company_ids uuid[] not null default '{}'");
        DB::statement("revoke all on account_erasures from {$app}");
        DB::statement("grant select, update (files_erased_at) on account_erasures to {$retention}");
        DB::statement("grant select, update (erase_at) on account_deletions to {$retention}");
        DB::statement("grant select (id) on users to {$retention}");

        foreach ($this->deleteTriggers() as $trigger) {
            $this->replace($trigger, str_replace(' FOR EACH ROW EXECUTE ', ' FOR EACH ROW WHEN ('.self::GUARD.') EXECUTE ', $trigger->definition));
        }

        DB::statement(<<<'SQL'
            create function public.erase_account(erased_user uuid, erasing_at timestamptz, repeating boolean) returns boolean
            language plpgsql volatile security definer set search_path = pg_catalog, pg_temp
            as $$
            declare
                erased_companies uuid[];
                deletion text;
            begin
                -- Žádost po lhůtě; obnovení ji smaže, takže ze dvou souběžných vyhraje jedno. Po obnově zálohy chybět smí.
                delete from public.account_deletions d where d.user_id = erased_user and d.erase_at <= erasing_at;
                if not found and not repeating then
                    return false;
                end if;

                -- Zámky zastaví souběžné zápisy: nový řádek na firmu i uživatele odkazuje cizím klíčem.
                perform from public.users u where u.id = erased_user for update;
                if not found then
                    return false;
                end if;
                erased_companies := array(select m.company_id from public.memberships m where m.user_id = erased_user);
                perform from public.companies c where c.id = any (erased_companies) order by c.id for update;
                if exists (select from public.memberships m where m.company_id = any (erased_companies) and m.user_id <> erased_user) then
                    raise exception 'Účet % nejde smazat: v jeho firmě je ještě někdo další.', erased_user using errcode = '55000';
                end if;

                select 'with '
                    || string_agg(format('%I as (delete from public.%I where %I = %s)', 'erased_' || owned.relname, owned.relname, owned.attname,
                        case when owned.relname = 'users' or owned.attname = 'user_id' then '$1' else 'any ($2)' end), ', ')
                    || ' select 1'
                into deletion
                from (
                    -- Firemní tabulka podle firmy, uživatelská podle uživatele, `companies` a `users` podle vlastního ID.
                    select distinct on (c.oid) c.relname, a.attname
                    from pg_class c
                    join pg_attribute a on a.attrelid = c.oid and a.attnum > 0 and not a.attisdropped
                    where c.relnamespace = 'public'::regnamespace and c.relkind in ('r', 'p') and not c.relispartition
                        and c.relname <> 'erasure_ledger'
                        and (a.attname in ('company_id', 'user_id') or (a.attname = 'id' and c.relname in ('companies', 'users')))
                    order by c.oid, a.attname
                ) owned;
                execute deletion using erased_user, erased_companies;

                insert into public.account_erasures as known (account_id, company_ids, erased_at) values (erased_user, erased_companies, erasing_at)
                on conflict (account_id) do update
                    set company_ids = known.company_ids || excluded.company_ids, erased_at = excluded.erased_at, files_erased_at = null;

                return true;
            end
            $$
            SQL);
        DB::statement('revoke all on function public.erase_account(uuid, timestamptz, boolean) from public');
        DB::statement("grant execute on function public.erase_account(uuid, timestamptz, boolean) to {$retention}");
    }

    public function down(): void
    {
        $retention = DB::getQueryGrammar()->wrap(Roles::RETENTION);
        DB::statement('drop function public.erase_account(uuid, timestamptz, boolean)');
        foreach ($this->deleteTriggers() as $trigger) {
            $this->replace($trigger, (string) preg_replace('/ FOR EACH ROW WHEN \(.*\) EXECUTE /', ' FOR EACH ROW EXECUTE ', $trigger->definition));
        }
        DB::statement("revoke select (id) on users from {$retention}");
        DB::statement("revoke select, update (erase_at) on account_deletions from {$retention}");
        Schema::dropIfExists('account_erasures');
    }

    /** @return list<object{name: string, relation: string, definition: string}> triggery, které se pouštějí na smazání řádku */
    private function deleteTriggers(): array
    {
        /** @var list<object{name: string, relation: string, definition: string}> $triggers */
        $triggers = DB::select(<<<'SQL'
            select quote_ident(t.tgname) as name, t.tgrelid::regclass::text as relation, pg_get_triggerdef(t.oid) as definition
            from pg_trigger t
            join pg_class c on c.oid = t.tgrelid
            where c.relnamespace = 'public'::regnamespace and not t.tgisinternal
                and t.tgtype & 1 = 1 and t.tgtype & 8 = 8
            order by relation, name
            SQL);

        return $triggers;
    }

    /** @param  object{name: string, relation: string, definition: string}  $trigger */
    private function replace(object $trigger, string $definition): void
    {
        if ($definition === $trigger->definition) {
            throw new LogicException("Trigger {$trigger->name} má nečekaný tvar: {$definition}");
        }
        DB::statement("drop trigger {$trigger->name} on {$trigger->relation}");
        DB::statement($definition);
    }
};
