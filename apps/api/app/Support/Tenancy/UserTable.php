<?php

namespace App\Support\Tenancy;

use App\Support\Tenancy\Internal\RowPolicies;
use Illuminate\Support\Facades\DB;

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
}
