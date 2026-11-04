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
        $constraint = $grammar->wrap("{$table}_{$column}_check");
        DB::statement("alter table {$tableName} add column {$columnName} {$type} not null");
        DB::statement("alter table {$tableName} add constraint {$constraint} check (not isempty({$columnName}) and not lower_inf({$columnName}) and not upper_inf({$columnName}) and lower_inc({$columnName}) and not upper_inc({$columnName}))");
    }
}
