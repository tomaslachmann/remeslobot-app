<?php

namespace Tests\Support;

use App\Support\Tenancy\Roles;
use Illuminate\Support\Facades\DB;

/** Klasifikace všech tabulek a bezpečnostní pravidla schématu public. */
final class TableIsolationAssertions
{
    public static function check(): void
    {
        $tables = DB::select(<<<'SQL'
            select c.relname as table_name,
                   exists (select 1 from pg_attribute a where a.attrelid = c.oid and a.attname = 'company_id' and not a.attisdropped) as has_company,
                   exists (select 1 from pg_attribute a where a.attrelid = c.oid and a.attname = 'user_id' and not a.attisdropped) as has_user,
                   case when c.relname = 'companies' then 'id' else 'company_id' end as owner_column,
                   c.relrowsecurity as rls_enabled,
                   c.relforcerowsecurity as rls_forced,
                   exists (select 1 from pg_trigger t where t.tgrelid = c.oid and t.tgname = 'require_action_for_delete' and t.tgenabled = 'O') as delete_guard,
                   exists (select 1 from pg_trigger t where t.tgrelid = c.oid and t.tgname = 'require_user_action_for_delete' and t.tgenabled = 'O') as user_delete_guard,
                   coalesce(json_agg(json_build_object('cmd', p.cmd, 'permissive', p.permissive, 'qual', p.qual, 'with_check', p.with_check) order by p.cmd)
                            filter (where p.policyname is not null), '[]') as policies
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
        expect(array_column($tables, 'table_name'))->toContain('companies', 'memberships', 'action_invocations', ...TechnicalLogs::TABLES, ...AppendOnlyTables::TABLES);

        // Sdílené provozní tabulky bez firemních a uživatelských záznamů.
        $shared = [
            'migrations' => 'historie migrací frameworku',
            'cache' => 'cache frameworku',
            'cache_locks' => 'zámky cache',
            'queue_jobs' => 'fronta frameworku',
            'job_batches' => 'dávky fronty',
            'failed_jobs' => 'selhání fronty',
            'holidays' => 'sdílené referenční svátky',
            'vat_rates' => 'sdílené referenční sazby DPH (#46)',
            'rule_templates' => 'sdílené šablony dohod oborů (#262)',
            'usd_exchange_rates' => 'sdílené denní kurzy USD z ČNB pro převod útraty (#1117)',
            'event_consumers' => 'globální kurzory konzumentů',
            'account_erasures' => 'záznam o výmazu účtu, jen ID a časy; čte ho jen retenční role (#1627)',
            'account_erasure_follow_ups' => 'co se má stát po výmazu účtu, nejvýš den; čte to jen retenční role (#1627)',
            'sign_in_codes' => 'kódy z SMS a e-mailu před ověřením uživatele; jen otisky adresy a kódu (#13, #210)',
            'sign_in_locks' => 'zámky špatných kódů před ověřením uživatele; jen otisky klíčů (#13)',
            'sign_in_nonces' => 'jednorázové nonce pro Apple a Google a doklady o ověřeném e-mailu před ověřením uživatele; jen otisky (#13, #210)',
        ];
        // Tabulky s firmou mimo RLS, které aplikace nevidí vůbec: čte a zapisuje je jen úzká funkce SECURITY DEFINER.
        $definerOnly = DefinerOnlyTables::TABLES;
        foreach ($tables as $t) {
            if (array_key_exists($t->table_name, $definerOnly)) {
                expect($t->rls_enabled)->toBeFalse("{$t->table_name}: výjimka nemá RLS")
                    ->and($t->has_company)->toBeTrue()
                    ->and(TablePrivileges::for(Roles::APP, $t->table_name))->toBe([], "{$t->table_name}: aplikace tabulku nesmí číst ani zapisovat");

                continue;
            }
            if (array_key_exists($t->table_name, $shared)) {
                expect($t->rls_enabled)->toBeFalse("{$t->table_name}: výjimka nemá RLS")
                    ->and($t->has_company)->toBeFalse()->and($t->has_user)->toBeFalse();

                continue;
            }
            $userTable = $t->table_name === 'users' || ($t->has_user && ! $t->has_company);
            if ($userTable) {
                UserPolicyAssertions::check($t);

                continue;
            }
            expect($t->table_name === 'companies' || $t->has_company)->toBeTrue("{$t->table_name}: nezařazená tabulka");
            $context = "(NULLIF(current_setting('app.company_id'::text, true), ''::text))::uuid";
            $company = "({$t->owner_column} = {$context})";
            $write = "({$company} AND (({$t->owner_column})::text = current_setting('app.in_action'::text, true)))";

            expect($t->rls_enabled)->toBeTrue("{$t->table_name}: RLS vypnutá")
                ->and($t->rls_forced)->toBeTrue("{$t->table_name}: RLS není vynucená");

            if (in_array($t->table_name, TechnicalLogs::TABLES, true)) {
                $columns = TechnicalLogs::UPDATABLE[$t->table_name] ?? [];
                $updatable = $columns !== [];
                expect($t->delete_guard)->toBeFalse("{$t->table_name}: technický log nemá trigger proti mazání, mazat ho aplikace nesmí vůbec")
                    ->and(TablePrivileges::for(Roles::APP, $t->table_name))->toBe(['select', 'insert'])
                    ->and(TablePrivileges::updatableColumns(Roles::APP, $t->table_name))->toBe($columns, "{$t->table_name}: aplikace smí měnit jen sloupce stavu")
                    ->and(json_decode($t->policies, true))->toBe([
                        ['cmd' => 'INSERT', 'permissive' => 'PERMISSIVE', 'qual' => null, 'with_check' => "(NOT ({$t->owner_column} IS DISTINCT FROM {$context}))"],
                        ['cmd' => 'SELECT', 'permissive' => 'PERMISSIVE', 'qual' => $company, 'with_check' => null],
                        ...($updatable ? [['cmd' => 'UPDATE', 'permissive' => 'PERMISSIVE', 'qual' => $company, 'with_check' => $company]] : []),
                    ], "{$t->table_name}: technický log má jen čtení podle firmy a zápis podle kontextu, měnitelný i změnu ve firmě");

                continue;
            }

            // Tabulky jen pro připisování (CompanyTable::appendOnly): čtení podle firmy, zápis jen
            // v akci; měnit a mazat aplikace nesmí vůbec, takže trigger proti mazání nemají.
            if (in_array($t->table_name, AppendOnlyTables::TABLES, true)) {
                expect($t->delete_guard)->toBeFalse("{$t->table_name}: tabulka jen pro připisování nemá trigger proti mazání")
                    ->and(TablePrivileges::for(Roles::APP, $t->table_name))->toBe(['select', 'insert'])
                    ->and(json_decode($t->policies, true))->toBe([
                        ['cmd' => 'INSERT', 'permissive' => 'PERMISSIVE', 'qual' => null, 'with_check' => $write],
                        ['cmd' => 'SELECT', 'permissive' => 'PERMISSIVE', 'qual' => $company, 'with_check' => null],
                    ], "{$t->table_name}: tabulka jen pro připisování má jen čtení podle firmy a zápis v akci");

                continue;
            }

            $policies = json_decode($t->policies, true);
            if ($t->table_name === 'memberships') {
                $ownMembershipPolicies = array_values(array_filter($policies, fn ($p) => $p['cmd'] === 'SELECT' && str_contains($p['qual'], 'app.user_id')));
                expect($ownMembershipPolicies)->toHaveCount(1)
                    ->and($ownMembershipPolicies[0]['qual'])->toBe("(user_id = (NULLIF(current_setting('app.user_id'::text, true), ''::text))::uuid)");
                $policies = array_values(array_filter($policies, fn ($p) => ! ($p['cmd'] === 'SELECT' && str_contains($p['qual'], 'app.user_id'))));
            }

            // Řádky jednoho uživatele firmy (CompanyTable::ownedByUser): restriktivní politika vlastníka navíc.
            if (in_array($t->table_name, UserOwnedCompanyTables::TABLES, true)) {
                $owner = "(user_id = (NULLIF(current_setting('app.user_id'::text, true), ''::text))::uuid)";
                $restrictive = array_values(array_filter($policies, fn ($p) => $p['permissive'] === 'RESTRICTIVE'));
                expect($restrictive)->toBe([['cmd' => 'ALL', 'permissive' => 'RESTRICTIVE', 'qual' => $owner, 'with_check' => $owner]], "{$t->table_name}: čekám restriktivní politiku vlastníka");
                $policies = array_values(array_filter($policies, fn ($p) => $p['permissive'] !== 'RESTRICTIVE'));
            }

            expect($t->delete_guard)->toBeTrue("{$t->table_name}: chybí trigger proti mazání mimo akci")
                ->and($policies)->toBe([
                    ['cmd' => 'DELETE', 'permissive' => 'PERMISSIVE', 'qual' => $write, 'with_check' => null],
                    ['cmd' => 'INSERT', 'permissive' => 'PERMISSIVE', 'qual' => null, 'with_check' => $write],
                    ['cmd' => 'SELECT', 'permissive' => 'PERMISSIVE', 'qual' => $company, 'with_check' => null],
                    ['cmd' => 'UPDATE', 'permissive' => 'PERMISSIVE', 'qual' => $company, 'with_check' => $write],
                ], "{$t->table_name}: čekám přesně čtyři politiky");
        }
    }
}
