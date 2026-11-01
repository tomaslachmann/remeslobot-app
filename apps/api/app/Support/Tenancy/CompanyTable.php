<?php

namespace App\Support\Tenancy;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\ColumnDefinition;
use Illuminate\Support\Facades\DB;

/**
 * Pomocníci pro migrace firemních tabulek (ADR 0038).
 */
final class CompanyTable
{
    private const CURRENT_COMPANY = "nullif(current_setting('app.company_id', true), '')::uuid";

    /**
     * Sloupec `company_id` a unikát `(company_id, id)`, na který míří složené cizí klíče.
     */
    public static function scope(Blueprint $table): void
    {
        $table->foreignUuid('company_id')->constrained('companies')->restrictOnDelete();
        $table->unique(['company_id', 'id']);
    }

    /**
     * Cizí klíč na záznam téže firmy: `(company_id, $column) → $on(company_id, id)`.
     * Odkaz na záznam jiné firmy databáze odmítne.
     */
    public static function foreign(Blueprint $table, string $column, string $on): ColumnDefinition
    {
        $definition = $table->uuid($column);
        $table->index(['company_id', $column]);
        $table->foreign(['company_id', $column])->references(['company_id', 'id'])->on($on)->restrictOnDelete();

        return $definition;
    }

    /**
     * Zapne RLS s politikou pro čtení i zápis. Volá se po vytvoření tabulky.
     */
    public static function enableRls(string $table, string $column = 'company_id', ?string $connection = null): void
    {
        $db = DB::connection($connection);
        $grammar = $db->getQueryGrammar();
        $quotedTable = $grammar->wrapTable($table);
        $condition = sprintf('%s = %s', $grammar->wrap($column), self::CURRENT_COMPANY);

        $db->statement("alter table {$quotedTable} enable row level security");
        $db->statement("alter table {$quotedTable} force row level security");
        $db->statement("create policy company_isolation on {$quotedTable} using ({$condition}) with check ({$condition})");
    }
}
