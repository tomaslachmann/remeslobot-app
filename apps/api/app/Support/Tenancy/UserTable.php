<?php

namespace App\Support\Tenancy;

use App\Support\Tenancy\Internal\RowPolicies;
use Illuminate\Support\Facades\DB;
use LogicException;

/** Politiky uživatelských tabulek podle vlastníka, nikoli firmy aktéra. */
final class UserTable
{
    public static function enableRls(string $table, string $column = 'user_id', ?string $connection = null): void
    {
        $db = DB::connection($connection);
        $owner = $db->getQueryGrammar()->wrap($column).' = '.RowPolicies::CURRENT_USER;
        $write = "({$owner}) and (".RowPolicies::USER_ACTION.')';
        RowPolicies::enable($db, $table, [
            'select' => ['using' => $owner],
            'insert' => ['check' => $write],
            'update' => ['using' => $owner, 'check' => $write],
            'delete' => ['using' => $write],
        ], 'user');
        RowPolicies::requireUserActionForDelete($db, $table);
    }

    /** Čitelné jsou pouze profily členů s přijatým členstvím ve zvolené firmě. */
    public static function readableByCompanyMembers(string $table = 'users', ?string $connection = null): void
    {
        $db = DB::connection($connection);
        $tableName = $db->getQueryGrammar()->wrapTable($table);
        $db->statement("create policy user_company_select on {$tableName} for select using (exists (
            select 1 from public.memberships m where m.user_id = {$tableName}.id
            and m.company_id = ".RowPolicies::CURRENT_COMPANY." and m.state = 'active'))");
    }

    /** Majitel si může vypsat vlastní členství i před výběrem firmy. */
    public static function addOwnerRead(string $table = 'memberships', ?string $connection = null): void
    {
        $db = DB::connection($connection);
        $tableName = $db->getQueryGrammar()->wrapTable($table);
        $db->statement("create policy membership_user_select on {$tableName} for select using (user_id = ".RowPolicies::CURRENT_USER.')');
    }

    /**
     * Ověřenou identitu jde vložit jen tu, kterou v téže transakci ověřil způsob přihlášení:
     * restriktivní politika porovná řádek s transakčním příznakem `app.verified_identity`
     * (`druh:identifikátor`), který nastavuje jen přihlášení. Chrání to před omylem jako
     * `app.in_action`, ne před úmyslem, proto ho arch test hledá v kódu.
     */
    public static function requireVerifiedIdentity(string $table = 'user_identities', ?string $connection = null): void
    {
        $db = DB::connection($connection);
        $db->statement('create policy user_identity_verified on '.$db->getQueryGrammar()->wrapTable($table)
            ." as restrictive for insert with check (kind || ':' || identifier = current_setting('app.verified_identity', true))");
    }

    /**
     * Úzká funkce `SECURITY DEFINER`, která podle identifikátoru vrátí jen ID uživatele (ADR 0038):
     * jediný způsob, jak uživatele najít před známým `app.user_id`. Spustit ji smí jen aplikace.
     *
     * @param  string  $query  SQL s jedním parametrem `$1` (identifikátor), vrací jeden sloupec `uuid`
     */
    public static function lookupFunction(string $name, string $query, ?string $connection = null): void
    {
        self::definerFunction($name, 'identifier text', 'uuid', 'stable', $query, $connection);
    }

    /**
     * Úzká funkce `SECURITY DEFINER` pro proces bez uživatelského kontextu (retence), která vrací
     * jen ID uživatelů a jejich záznamů; obsah se pak čte a mění pod RLS uživatele.
     *
     * @param  string  $arguments  parametry funkce (`idle_before timestamptz, max_rows integer`)
     * @param  string  $returns  návratový typ (`table (user_id uuid, device_id uuid)`)
     */
    public static function retentionFunction(string $name, string $arguments, string $returns, string $query, ?string $connection = null): void
    {
        self::definerFunction($name, $arguments, $returns, 'stable', $query, $connection);
    }

    private static function definerFunction(string $name, string $arguments, string $returns, string $volatility, string $query, ?string $connection): void
    {
        $db = DB::connection($connection);
        $owner = $db->scalar('select current_user');
        if ($db->scalar("select pg_has_role(?, ?, 'MEMBER')", [Roles::APP, $owner]) === true) {
            throw new LogicException('Aplikační role nesmí být členem role vlastníka uživatelských funkcí.');
        }
        if ($db->scalar('select rolsuper or rolbypassrls from pg_roles where rolname = ?', [$owner]) !== true) {
            throw new LogicException('Vlastník uživatelských funkcí musí mít BYPASSRLS.');
        }
        $function = 'public.'.$db->getQueryGrammar()->wrap($name)."({$arguments})";
        $db->statement("create or replace function {$function} returns {$returns}
            language sql {$volatility} security definer set search_path = pg_catalog, pg_temp
            as \$definer\$ {$query} \$definer\$");
        $db->statement("revoke all on function {$function} from public");
        $db->statement("grant execute on function {$function} to ".$db->getQueryGrammar()->wrap(Roles::APP));
    }
}
