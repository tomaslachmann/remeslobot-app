<?php

namespace App\Support\Tenancy;

use Illuminate\Database\Connection;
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
     *
     * @param  bool  $index  index `(company_id, $column)`; vynech ho, jen když stejné sloupce
     *                       začínají jiný index nebo unikát tabulky
     */
    public static function foreign(Blueprint $table, string $column, string $on, bool $index = true): ColumnDefinition
    {
        $definition = $table->uuid($column);
        if ($index) {
            $table->index(['company_id', $column]);
        }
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
        $tenant = self::tenant($db, $column);
        $write = self::inAction($db, $column);

        self::policies($db, $table, [
            'select' => ['using' => $tenant],
            'insert' => ['check' => $write],
            'update' => ['using' => $tenant, 'check' => $write],
            'delete' => ['using' => $write],
        ]);

        // DELETE nemá WITH CHECK, takže by mimo akci nebo v kontextu jiné firmy, než za
        // kterou akce běží, tiše smazal 0 řádků. Trigger z toho udělá chybu, stejně jako
        // u INSERT a UPDATE.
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
        $db->statement(sprintf('create trigger require_action_for_delete before delete on %s for each statement execute function require_action_for_delete()', $db->getQueryGrammar()->wrapTable($table)));
    }

    /**
     * Místo `enableRls` pro firemní tabulku jen pro připisování (log událostí, ADR 0038):
     * číst jde jen data vlastní firmy, přidávat jen uvnitř `Actions::run`, měnit ani mazat
     * nic. Aplikační roli ({@see Roles::APP}) vezme UPDATE, DELETE i TRUNCATE, takže pokus
     * skončí chybou, ne tichou nulou; trigger proti mazání proto není potřeba.
     */
    public static function appendOnly(string $table, ?string $connection = null): void
    {
        $db = DB::connection($connection);
        Roles::assertMigratable($db, $table, [Roles::APP]);

        self::policies($db, $table, [
            'select' => ['using' => self::tenant($db, 'company_id')],
            'insert' => ['check' => self::inAction($db, 'company_id')],
        ]);

        $grammar = $db->getQueryGrammar();
        $db->statement("revoke update, delete, truncate on {$grammar->wrapTable($table)} from {$grammar->wrap(Roles::APP)}");
    }

    /**
     * RLS a práva pro technický log, který aplikace zapisuje mimo `Actions::run` (ADR 0035).
     * Zapisuje se spojením {@see Connections::LOG}: pod stejnou aplikační rolí, jen kvůli
     * samostatné transakci, kterou rollback volajícího nesmaže. Firma záznamu je firma
     * z `CompanyContext` na spojení, kterým se zapisuje nebo čte:
     * - číst jde jen záznamy firmy v kontextu, záznamy bez firmy (evaly) aplikace nevidí;
     * - zapsat jde jen záznam firmy v kontextu, bez kontextu jen záznam bez firmy;
     * - měnit ani mazat aplikace nesmí vůbec (chyba, ne tichá nula);
     * - číst a mazat napříč firmami smí jen retenční role.
     *
     * Práva nastaví celá a nezávisle na výchozích právech schématu: oběma rolím
     * ({@see Roles}) všechno odebere, pak aplikaci dá čtení a zápis, retenci čtení
     * a mazání. Role musí existovat a migrace musí běžet pod vlastníkem, ne pod žádnou z nich.
     */
    public static function enableLogRls(string $table, ?string $connection = null): void
    {
        $db = DB::connection($connection);
        $quoted = $db->getQueryGrammar()->wrapTable($table);
        $column = $db->getQueryGrammar()->wrap('company_id');
        $grants = [
            Roles::APP => 'select, insert',
            Roles::RETENTION => 'select, delete',
        ];

        Roles::assertMigratable($db, $table, array_keys($grants));

        self::policies($db, $table, [
            'select' => ['using' => self::tenant($db, 'company_id')],
            'insert' => ['check' => sprintf('%s is not distinct from %s', $column, self::CURRENT_COMPANY)],
        ]);

        $wrap = fn (string $role) => $db->getQueryGrammar()->wrap($role);
        $db->statement(sprintf('revoke all on %s from %s', $quoted, implode(', ', array_map($wrap, array_keys($grants)))));
        foreach ($grants as $role => $privileges) {
            $db->statement(sprintf('grant %s on %s to %s', $privileges, $quoted, $wrap($role)));
        }
    }

    /**
     * Zapne a vynutí RLS (i pro vlastníka tabulky) a vytvoří politiky `company_<příkaz>`.
     *
     * @param  array<'select'|'insert'|'update'|'delete', array{using?: string, check?: string}>  $policies
     */
    private static function policies(Connection $db, string $table, array $policies): void
    {
        $quoted = $db->getQueryGrammar()->wrapTable($table);

        $db->statement("alter table {$quoted} enable row level security");
        $db->statement("alter table {$quoted} force row level security");

        foreach ($policies as $command => $policy) {
            $db->statement(sprintf(
                'create policy company_%s on %s for %s%s%s',
                $command,
                $quoted,
                $command,
                isset($policy['using']) ? " using ({$policy['using']})" : '',
                isset($policy['check']) ? " with check ({$policy['check']})" : '',
            ));
        }
    }

    /**
     * Zápis jen uvnitř `Actions::run` a jen do firmy, za kterou akce běží (ADR 0035).
     */
    private static function inAction(Connection $db, string $column): string
    {
        return sprintf("%s and %s::text = current_setting('app.in_action', true)", self::tenant($db, $column), $db->getQueryGrammar()->wrap($column));
    }

    private static function tenant(Connection $db, string $column): string
    {
        return sprintf('%s = %s', $db->getQueryGrammar()->wrap($column), self::CURRENT_COMPANY);
    }
}
