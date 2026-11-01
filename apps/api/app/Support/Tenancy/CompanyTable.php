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
     * Zapne RLS: číst jde jen data vlastní firmy, zapisovat navíc jen uvnitř
     * `Actions::run`. Volá se po vytvoření tabulky.
     */
    public static function enableRls(string $table, string $column = 'company_id', ?string $connection = null): void
    {
        $db = DB::connection($connection);
        $grammar = $db->getQueryGrammar();
        $quotedTable = $grammar->wrapTable($table);
        $tenant = sprintf('%s = %s', $grammar->wrap($column), self::CURRENT_COMPANY);
        // Zápis jen uvnitř `Actions::run` a jen do firmy, za kterou akce běží (ADR 0035).
        $write = sprintf("%s and %s::text = current_setting('app.in_action', true)", $tenant, $grammar->wrap($column));

        $db->statement("alter table {$quotedTable} enable row level security");
        $db->statement("alter table {$quotedTable} force row level security");
        $db->statement("create policy company_read on {$quotedTable} for select using ({$tenant})");
        $db->statement("create policy company_insert on {$quotedTable} for insert with check ({$write})");
        $db->statement("create policy company_update on {$quotedTable} for update using ({$tenant}) with check ({$write})");
        $db->statement("create policy company_delete on {$quotedTable} for delete using ({$write})");

        // DELETE nemá WITH CHECK, takže by mimo akci nebo v kontextu jiné firmy, než za
        // kterou akce běží, tiše smazal 0 řádků. Trigger z toho udělá chybu, stejně jako
        // u INSERT a UPDATE. Vnořená akce za jinou firmu přepne příznak i kontext.
        $db->statement(<<<'SQL'
            create or replace function require_action_for_delete() returns trigger language plpgsql as $$
            begin
                if coalesce(current_setting('app.in_action', true), '') = ''
                    or current_setting('app.in_action', true) is distinct from current_setting('app.company_id', true) then
                    raise exception 'Mazat firemní data jde jen přes Actions::run.' using errcode = '42501';
                end if;
                return old;
            end
            $$
            SQL);
        $db->statement("create trigger require_action_for_delete before delete on {$quotedTable} for each statement execute function require_action_for_delete()");
    }
}
