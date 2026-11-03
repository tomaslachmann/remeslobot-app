<?php

namespace App\Support\Tenancy;

use App\Support\Tenancy\Internal\RowPolicies;
use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\ColumnDefinition;
use Illuminate\Support\Facades\DB;

/**
 * Pomocníci pro migrace firemních tabulek (ADR 0038).
 */
final class CompanyTable
{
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

        RowPolicies::enable($db, $table, [
            'select' => ['using' => $tenant],
            'insert' => ['check' => $write],
            'update' => ['using' => $tenant, 'check' => $write],
            'delete' => ['using' => $write],
        ]);

        // DELETE nemá WITH CHECK, takže by mimo akci nebo v kontextu jiné firmy, než za
        // kterou akce běží, tiše smazal 0 řádků. Trigger z toho udělá chybu, stejně jako
        // u INSERT a UPDATE.
        RowPolicies::requireActionForDelete($db, $table);
    }

    /**
     * Firemní tabulka, jejíž řádky patří jednomu uživateli firmy (rozhovor řemeslníka s parťákem):
     * k politikám z {@see enableRls()} přidá restriktivní politiku, takže číst, zapisovat i mazat
     * jde jen řádky uživatele z `UserContext` (`app.user_id`). Kolega ve stejné firmě je nevidí
     * a bez uživatelského kontextu (zákazník, portál) do nich nikdo nezapíše. Volá se po `enableRls`.
     */
    public static function ownedByUser(string $table, string $column = 'user_id', ?string $connection = null): void
    {
        $db = DB::connection($connection);
        $owner = sprintf('%s = %s', $db->getQueryGrammar()->wrap($column), RowPolicies::CURRENT_USER);
        $db->statement(sprintf(
            'create policy company_user_owner on %s as restrictive for all using (%s) with check (%s)',
            $db->getQueryGrammar()->wrapTable($table), $owner, $owner,
        ));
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

        RowPolicies::enable($db, $table, [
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
        self::logRls($table, $connection);
    }

    /**
     * Technický log se stavem, který se během zápisu mění (tah parťáka: běží, hotovo): jako
     * {@see enableLogRls()} a navíc smí aplikace v kontextu firmy měnit jen sloupce `$updatable`
     * (sloupcové právo). Mazat dál nesmí a firmu záznamu změnit nejde (WITH CHECK podle kontextu).
     *
     * @param  non-empty-list<string>  $updatable
     */
    public static function enableUpdatableLogRls(string $table, array $updatable, ?string $connection = null): void
    {
        self::logRls($table, $connection, $updatable);
    }

    /**
     * @param  list<string>  $updatable  sloupce, které smí aplikace měnit; prázdné = jen připisovat
     */
    private static function logRls(string $table, ?string $connection, array $updatable = []): void
    {
        $db = DB::connection($connection);
        $quoted = $db->getQueryGrammar()->wrapTable($table);
        $column = $db->getQueryGrammar()->wrap('company_id');
        $grants = [
            Roles::APP => 'select, insert'.($updatable === [] ? '' : ', update ('.$db->getQueryGrammar()->columnize($updatable).')'),
            Roles::RETENTION => 'select, delete',
        ];
        $tenant = self::tenant($db, 'company_id');
        $update = ['update' => ['using' => $tenant, 'check' => $tenant]];

        Roles::assertMigratable($db, $table, array_keys($grants));

        RowPolicies::enable($db, $table, [
            'select' => ['using' => $tenant],
            'insert' => ['check' => sprintf('%s is not distinct from %s', $column, RowPolicies::CURRENT_COMPANY)],
            ...($updatable === [] ? [] : $update),
        ]);

        $wrap = fn (string $role) => $db->getQueryGrammar()->wrap($role);
        $db->statement(sprintf('revoke all on %s from %s', $quoted, implode(', ', array_map($wrap, array_keys($grants)))));
        foreach ($grants as $role => $privileges) {
            $db->statement(sprintf('grant %s on %s to %s', $privileges, $quoted, $wrap($role)));
        }
    }

    /** Zápis jen v akci za firmu dané položky. */
    private static function inAction(Connection $db, string $column): string
    {
        return sprintf("%s and %s::text = current_setting('app.in_action', true)", self::tenant($db, $column), $db->getQueryGrammar()->wrap($column));
    }

    private static function tenant(Connection $db, string $column): string
    {
        return sprintf('%s = %s', $db->getQueryGrammar()->wrap($column), RowPolicies::CURRENT_COMPANY);
    }
}
