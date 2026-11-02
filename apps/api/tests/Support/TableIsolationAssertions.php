<?php

namespace Tests\Support;

use App\Support\Tenancy\Roles;
use Illuminate\Support\Facades\DB;

/** Klasifikace všech tabulek a bezpečnostní pravidla schématu public. */
final class TableIsolationAssertions
{
    public static function check(): void
    {
        $tabulky = DB::select(<<<'SQL'
            select c.relname as tabulka,
                   exists (select 1 from pg_attribute a where a.attrelid = c.oid and a.attname = 'company_id' and not a.attisdropped) as has_company,
                   exists (select 1 from pg_attribute a where a.attrelid = c.oid and a.attname = 'user_id' and not a.attisdropped) as has_user,
                   case when c.relname = 'companies' then 'id' else 'company_id' end as sloupec,
                   c.relrowsecurity as zapnuta,
                   c.relforcerowsecurity as vynucena,
                   exists (select 1 from pg_trigger t where t.tgrelid = c.oid and t.tgname = 'require_action_for_delete' and t.tgenabled = 'O') as hlida_mazani,
                   exists (select 1 from pg_trigger t where t.tgrelid = c.oid and t.tgname = 'require_user_action_for_delete' and t.tgenabled = 'O') as user_delete_guard,
                   coalesce(json_agg(json_build_object('cmd', p.cmd, 'permissive', p.permissive, 'qual', p.qual, 'with_check', p.with_check) order by p.cmd)
                            filter (where p.policyname is not null), '[]') as politiky
            from pg_class c
            join pg_namespace n on n.oid = c.relnamespace and n.nspname = 'public'
            left join pg_policies p on p.schemaname = n.nspname and p.tablename = c.relname
            where c.relkind in ('r', 'p')
            group by c.oid, c.relname, c.relrowsecurity, c.relforcerowsecurity
            SQL);

        $unsafeViews = DB::select("select relname from pg_class c join pg_namespace n on n.oid = c.relnamespace where n.nspname = 'public' and c.relkind in ('v', 'm') and not coalesce(c.reloptions @> array['security_invoker=true'], false)");
        expect($unsafeViews)->toBe([], 'Pohled musí mít security_invoker=true.');
        $unsafeFunctions = DB::select("select proname from pg_proc p join pg_namespace n on n.oid = p.pronamespace where n.nspname = 'public' and p.prosecdef and not ('search_path=pg_catalog, pg_temp' = any(coalesce(p.proconfig, array[]::text[])))");
        expect($unsafeFunctions)->toBe([], 'SECURITY DEFINER potřebuje bezpečný search_path s pg_temp na konci.');

        // Technické logy zapisuje aplikace mimo Actions::run (ADR 0035, CompanyTable::enableLogRls):
        // čtou se jen v kontextu firmy, zapisují bez příznaku akce a měnit ani mazat je aplikace nesmí.
        expect(array_column($tabulky, 'tabulka'))->toContain('companies', 'memberships', 'action_invocations', ...TechnickeLogy::TABULKY, ...AppendOnlyTables::TABLES);

        // Sdílené provozní tabulky bez firemních a uživatelských záznamů.
        $shared = [
            'migrations' => 'historie migrací frameworku',
            'cache' => 'cache frameworku',
            'cache_locks' => 'zámky cache',
            'queue_jobs' => 'fronta frameworku',
            'job_batches' => 'dávky fronty',
            'failed_jobs' => 'selhání fronty',
            'holidays' => 'sdílené referenční svátky',
            'event_consumers' => 'globální kurzory konzumentů',
        ];
        foreach ($tabulky as $t) {
            if (array_key_exists($t->tabulka, $shared)) {
                expect($t->zapnuta)->toBeFalse("{$t->tabulka}: výjimka nemá RLS")
                    ->and($t->has_company)->toBeFalse()->and($t->has_user)->toBeFalse();

                continue;
            }
            $userTable = $t->tabulka === 'users' || ($t->has_user && ! $t->has_company);
            if ($userTable) {
                UserPolicyAssertions::check($t);

                continue;
            }
            expect($t->tabulka === 'companies' || $t->has_company)->toBeTrue("{$t->tabulka}: nezařazená tabulka");
            $kontext = "(NULLIF(current_setting('app.company_id'::text, true), ''::text))::uuid";
            $firma = "({$t->sloupec} = {$kontext})";
            $zapis = "({$firma} AND (({$t->sloupec})::text = current_setting('app.in_action'::text, true)))";

            expect($t->zapnuta)->toBeTrue("{$t->tabulka}: RLS vypnutá")
                ->and($t->vynucena)->toBeTrue("{$t->tabulka}: RLS není vynucená");

            if (in_array($t->tabulka, TechnickeLogy::TABULKY, true)) {
                expect($t->hlida_mazani)->toBeFalse("{$t->tabulka}: technický log nemá trigger proti mazání, mazat ho aplikace nesmí vůbec")
                    ->and(json_decode($t->politiky, true))->toBe([
                        ['cmd' => 'INSERT', 'permissive' => 'PERMISSIVE', 'qual' => null, 'with_check' => "(NOT ({$t->sloupec} IS DISTINCT FROM {$kontext}))"],
                        ['cmd' => 'SELECT', 'permissive' => 'PERMISSIVE', 'qual' => $firma, 'with_check' => null],
                    ], "{$t->tabulka}: technický log má jen čtení podle firmy a zápis podle kontextu");

                continue;
            }

            // Tabulky jen pro připisování (CompanyTable::appendOnly): čtení podle firmy, zápis jen
            // v akci; měnit a mazat aplikace nesmí vůbec, takže trigger proti mazání nemají.
            if (in_array($t->tabulka, AppendOnlyTables::TABLES, true)) {
                expect($t->hlida_mazani)->toBeFalse("{$t->tabulka}: tabulka jen pro připisování nemá trigger proti mazání")
                    ->and(\pravaNaTabulce(Roles::APP, $t->tabulka))->toBe(['select', 'insert'])
                    ->and(json_decode($t->politiky, true))->toBe([
                        ['cmd' => 'INSERT', 'permissive' => 'PERMISSIVE', 'qual' => null, 'with_check' => $zapis],
                        ['cmd' => 'SELECT', 'permissive' => 'PERMISSIVE', 'qual' => $firma, 'with_check' => null],
                    ], "{$t->tabulka}: tabulka jen pro připisování má jen čtení podle firmy a zápis v akci");

                continue;
            }

            $policies = json_decode($t->politiky, true);
            if ($t->tabulka === 'memberships') {
                $ownMembershipPolicies = array_values(array_filter($policies, fn ($p) => $p['cmd'] === 'SELECT' && str_contains($p['qual'], 'app.user_id')));
                expect($ownMembershipPolicies)->toHaveCount(1)
                    ->and($ownMembershipPolicies[0]['qual'])->toBe("(user_id = (NULLIF(current_setting('app.user_id'::text, true), ''::text))::uuid)");
                $policies = array_values(array_filter($policies, fn ($p) => ! ($p['cmd'] === 'SELECT' && str_contains($p['qual'], 'app.user_id'))));
            }

            expect($t->hlida_mazani)->toBeTrue("{$t->tabulka}: chybí trigger proti mazání mimo akci")
                ->and($policies)->toBe([
                    ['cmd' => 'DELETE', 'permissive' => 'PERMISSIVE', 'qual' => $zapis, 'with_check' => null],
                    ['cmd' => 'INSERT', 'permissive' => 'PERMISSIVE', 'qual' => null, 'with_check' => $zapis],
                    ['cmd' => 'SELECT', 'permissive' => 'PERMISSIVE', 'qual' => $firma, 'with_check' => null],
                    ['cmd' => 'UPDATE', 'permissive' => 'PERMISSIVE', 'qual' => $firma, 'with_check' => $zapis],
                ], "{$t->tabulka}: čekám přesně čtyři politiky");
        }
    }
}
