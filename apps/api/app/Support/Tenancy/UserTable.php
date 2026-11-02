<?php

namespace App\Support\Tenancy;

use App\Support\Tenancy\Internal\RowPolicies;
use Illuminate\Support\Facades\DB;

/** Politiky osobních tabulek; volitelná další podmínka čtení je jen pro users. */
final class UserTable
{
    public static function enableRls(string $table, string $column = 'user_id', ?string $connection = null, ?string $additionalRead = null): void
    {
        $db = DB::connection($connection);
        $column = $db->getQueryGrammar()->wrap($column);
        $owner = "{$column} = nullif(current_setting('app.user_id', true), '')::uuid";
        $read = $additionalRead === null ? $owner : "({$owner}) or ({$additionalRead})";
        $action = "coalesce(current_setting('app.in_action', true), '') <> '' and current_setting('app.in_action', true) = current_setting('app.company_id', true)";
        $write = "({$owner}) and ({$action})";

        RowPolicies::enable($db, $table, [
            'select' => ['using' => $read],
            'insert' => ['check' => $write],
            'update' => ['using' => $owner, 'check' => $write],
            'delete' => ['using' => $write],
        ], 'user');
        RowPolicies::requireActionForDelete($db, $table);
    }
}
