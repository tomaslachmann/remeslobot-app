<?php

namespace App\Support\Database;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Neprázdný interval [od, do) s konečnými mezemi v databázové migraci. Hodnoty `infinity`
 * a `-infinity` neprojdou nikdy; chybějící konec jen u intervalu otevřeného do budoucna.
 */
final class RangeColumn
{
    public static function bounded(string $table, string $column, string $type): void
    {
        if (! in_array($type, ['tstzrange', 'daterange'], true)) {
            throw new InvalidArgumentException('Nepodporovaný typ intervalu.');
        }
        $grammar = DB::getQueryGrammar();
        $tableName = $grammar->wrapTable($table);
        $columnName = $grammar->wrap($column);
        DB::statement("alter table {$tableName} add column {$columnName} {$type} not null");
        self::addBoundedCheck($table, $column);
    }

    /**
     * Přidá stejnou kontrolu k existujícímu sloupci NOT NULL. S `$openEnd` smí konec chybět
     * (`[od,)`, platí dál), konečný musí být jen zadaný konec.
     */
    public static function addBoundedCheck(string $table, string $column, bool $openEnd = false): void
    {
        $grammar = DB::getQueryGrammar();
        $tableName = $grammar->wrapTable($table);
        $columnName = $grammar->wrap($column);
        $constraint = $grammar->wrap("{$table}_{$column}_check");
        // upper_inf je nutné kvůli NULL v CHECKu: isfinite(NULL) je NULL a CHECK by prošel.
        $finiteEnd = "isfinite(upper({$columnName}))";
        $end = $openEnd ? "(upper_inf({$columnName}) or {$finiteEnd})" : "not upper_inf({$columnName}) and {$finiteEnd}";
        // lower_inc vyloučí prázdný interval i chybějící začátek.
        DB::statement("alter table {$tableName} add constraint {$constraint} check (lower_inc({$columnName}) and not upper_inc({$columnName}) and isfinite(lower({$columnName})) and {$end})");
    }
}
