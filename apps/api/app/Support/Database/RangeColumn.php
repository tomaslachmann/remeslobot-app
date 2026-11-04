<?php

namespace App\Support\Database;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Neprázdný konečný interval [od, do) v databázové migraci. */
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

    /** Přidá stejnou kontrolu k existujícímu sloupci NOT NULL. */
    public static function addBoundedCheck(string $table, string $column): void
    {
        $grammar = DB::getQueryGrammar();
        $tableName = $grammar->wrapTable($table);
        $columnName = $grammar->wrap($column);
        $constraint = $grammar->wrap("{$table}_{$column}_check");
        // lower_inc vyloučí prázdný interval i chybějící začátek; upper_inf je nutné kvůli NULL v CHECKu.
        DB::statement("alter table {$tableName} add constraint {$constraint} check (lower_inc({$columnName}) and not upper_inc({$columnName}) and not upper_inf({$columnName}) and isfinite(lower({$columnName})) and isfinite(upper({$columnName})))");
    }
}
