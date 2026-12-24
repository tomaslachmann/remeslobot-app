<?php

use App\Support\Registry\Named;
use App\Support\Tenancy\Roles;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Výmaz účtu, díl 2 (#1627, ADR 0040): firma s dalším člověkem a co se má stát až po výmazu.
 *
 * Firma, ve které je ještě někdo další, zůstává i s doklady a termíny; zmizí jen účet a řádky, které nesou `user_id`,
 * `membership_id` nebo jeho diktát (zprávy rozhovoru, paměť o něm, kontakty, přístupy, kalendář). Termíny a exporty na
 * členství odkazují, proto z něj zbyde kostra bez údajů ve stavu `erased`: jen ID. Na `users` pak odkazuje jen živé
 * členství, přes generovaný sloupec `account_id`.
 *
 * TODO(#582): v takové firmě zatím zůstávají texty odešlého člena v tabulkách bez těchto sloupců: vstupy příkazů
 * (`action_invocations.input`: zprávy, shrnutí, otázky hledání, oslovení, adresa) a návrhy a tahy nad jeho rozhovorem a
 * hledáním. Smazat je, než půjde pozvat druhého člověka; do té doby firma s dalším člověkem nastat nemůže.
 *
 * Údaj, který je potřeba ještě po výmazu (adresa pro poslední e-mail), přepíše táž transakce do
 * `account_erasure_follow_ups`. Řádek zmizí, jakmile je hotovo, nejpozději do dne (`ErasureFollowUps`).
 */
return new class extends Migration
{
    private const string OLD_SIGNATURE = 'public.erase_account(uuid, timestamptz, boolean)';

    private const string SIGNATURE = 'public.erase_account(uuid, timestamptz, boolean, uuid[])';

    public function up(): void
    {
        Roles::assertMigratable(DB::connection(), 'account_erasure_follow_ups', [Roles::APP, Roles::RETENTION]);
        $grammar = DB::getQueryGrammar();
        [$app, $retention] = [$grammar->wrap(Roles::APP), $grammar->wrap(Roles::RETENTION)];

        DB::statement('alter table memberships drop constraint memberships_state_check');
        DB::statement("alter table memberships add constraint memberships_state_check check (state in ('pending', 'active', 'erased'))");
        DB::statement("alter table memberships add constraint memberships_erased_check check (state <> 'erased' or (home_base_address is null and home_base_place_id is null and home_base_latitude is null and home_base_longitude is null and salutation is null))");
        DB::statement("alter table memberships add column account_id uuid generated always as (case when state <> 'erased' then user_id end) stored");
        DB::statement('alter table memberships drop constraint memberships_user_id_foreign');
        DB::statement('alter table memberships add constraint memberships_account_id_foreign foreign key (account_id) references users (id) on delete restrict');

        Schema::create('account_erasure_follow_ups', function (Blueprint $table): void {
            $table->uuid('account_id');
            $table->string('kind', 32);
            $table->text('payload');
            $table->timestampTz('erased_at');
            $table->timestampTz('next_attempt_at');
            $table->primary(['account_id', 'kind']);
        });
        DB::statement("alter table account_erasure_follow_ups add constraint account_erasure_follow_ups_kind_check check (kind ~ '".Named::PATTERN."')");
        DB::statement("revoke all on account_erasure_follow_ups from {$app}");
        DB::statement("grant select, delete, update (next_attempt_at) on account_erasure_follow_ups to {$retention}");

        // Co si výmaz odloží na potom. Volá ji jen `erase_account`.
        DB::statement(<<<'SQL'
            create function public.account_erasure_payloads(erased_user uuid) returns table (kind text, payload text)
            language sql stable set search_path = pg_catalog, pg_temp
            as $$ select 'last_email', e.email::text from public.user_emails e where e.user_id = $1 $$
            SQL);
        DB::statement('revoke all on function public.account_erasure_payloads(uuid) from public');

        DB::statement('drop function '.self::OLD_SIGNATURE);
        DB::statement(self::function());
        DB::statement('revoke all on function '.self::SIGNATURE.' from public');
        DB::statement('grant execute on function '.self::SIGNATURE." to {$retention}");
    }

    /**
     * Bez funkce výmazu, kterou předchozí migrace neumí založit znovu: účty se po návratu nemažou, nic se neztratí. Jakmile
     * ve firmě existuje kostra členství (`erased`), návrat skončí chybou: starý cizí klíč a stavy ji neznají.
     */
    public function down(): void
    {
        DB::statement('drop function '.self::SIGNATURE);
        DB::statement(<<<'SQL'
            create function public.erase_account(erased_user uuid, erasing_at timestamptz, repeating boolean) returns boolean
            language plpgsql volatile security definer set search_path = pg_catalog, pg_temp
            as $$ begin raise exception 'Výmaz účtu po návratu migrace neběží.' using errcode = '55000'; end $$
            SQL);
        DB::statement('revoke all on function '.self::OLD_SIGNATURE.' from public');
        DB::statement('drop function public.account_erasure_payloads(uuid)');
        Schema::dropIfExists('account_erasure_follow_ups');
        DB::statement('alter table memberships drop constraint memberships_erased_check');
        DB::statement('alter table memberships drop column account_id');
        DB::statement('alter table memberships drop constraint memberships_state_check');
        DB::statement("alter table memberships add constraint memberships_state_check check (state in ('pending', 'active'))");
        DB::statement('alter table memberships add constraint memberships_user_id_foreign foreign key (user_id) references users (id) on delete restrict');
    }

    /**
     * `known_companies` má význam jen u opakování po obnově ze zálohy: firmy, které výmaz účtu už jednou smazal. Záloha
     * může být starší než další člen firmy; firmu, která výmaz tehdy přežila, proto opakování nesmaže, ani když v ní teď
     * nikdo další není.
     */
    private static function function(): string
    {
        return <<<'SQL'
            create function public.erase_account(erased_user uuid, erasing_at timestamptz, repeating boolean, known_companies uuid[] default '{}') returns boolean
            language plpgsql volatile security definer set search_path = pg_catalog, pg_temp
            as $$
            declare
                own_companies uuid[];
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
                own_companies := array(select m.company_id from public.memberships m where m.user_id = erased_user);
                perform from public.companies c where c.id = any (own_companies) order by c.id for update;
                -- Až pod zámkem firem: ze dvou členů mazaných naráz smaže firmu ten druhý.
                erased_companies := array(
                    select own.id from unnest(own_companies) own (id)
                    where not exists (select from public.memberships m where m.company_id = own.id and m.user_id <> erased_user and m.state <> 'erased')
                        and (not repeating or own.id = any (known_companies)));

                if not repeating then
                    insert into public.account_erasure_follow_ups (account_id, kind, payload, erased_at, next_attempt_at)
                    select erased_user, f.kind, f.payload, erasing_at, erasing_at from public.account_erasure_payloads(erased_user) f
                    on conflict (account_id, kind) do update set payload = excluded.payload, erased_at = excluded.erased_at, next_attempt_at = excluded.next_attempt_at;
                end if;

                -- TODO(#582): smazat tu i vstupy příkazů, návrhy a tahy odešlého člena (viz popis migrace).
                -- Ve firmách, které zůstávají, zbyde z členství kostra a paměť firmy přestane odkazovat na paměť o členovi.
                update public.memberships m
                    set state = 'erased', home_base_address = null, home_base_place_id = null, home_base_latitude = null, home_base_longitude = null, salutation = null, address_form = default
                    where m.user_id = erased_user and m.company_id <> all (erased_companies);
                update public.memories o set supersedes_id = null
                    where o.user_id is distinct from erased_user and o.supersedes_id in (select m.id from public.memories m where m.user_id = erased_user);

                select 'with ' || string_agg(format('%I as (delete from public.%I where %s)', 'erased_' || owned.relname, owned.relname, owned.condition), ', ') || ' select 1'
                into deletion
                from (
                    -- Firemní tabulka podle firmy, osobní podle uživatele nebo jeho členství, `companies` a `users` podle ID.
                    select c.relname, string_agg(case
                        when a.attname = 'company_id' or c.relname = 'companies' then format('%I = any ($2)', a.attname)
                        when a.attname = 'membership_id' then 'membership_id in (select m.id from public.memberships m where m.user_id = $1)'
                        when a.attname = 'dictation_id' then 'dictation_id in (select d.id from public.dictations d where d.user_id = $1)'
                        else format('%I = $1', a.attname) end, ' or ') as condition
                    from pg_class c
                    join pg_attribute a on a.attrelid = c.oid and a.attnum > 0 and not a.attisdropped
                    where c.relnamespace = 'public'::regnamespace and c.relkind in ('r', 'p') and not c.relispartition
                        and c.relname <> 'erasure_ledger'
                        and (a.attname in ('company_id', 'user_id', 'membership_id', 'dictation_id') or (a.attname = 'id' and c.relname in ('companies', 'users')))
                        and not (c.relname = 'memberships' and a.attname = 'user_id')
                    group by c.oid, c.relname
                ) owned;
                execute deletion using erased_user, erased_companies;

                insert into public.account_erasures as known (account_id, company_ids, erased_at) values (erased_user, erased_companies, erasing_at)
                on conflict (account_id) do update
                    set company_ids = known.company_ids || excluded.company_ids, erased_at = excluded.erased_at, files_erased_at = null;

                return true;
            end
            $$
            SQL;
    }
};
