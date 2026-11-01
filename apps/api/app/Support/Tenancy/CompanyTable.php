<?php

namespace App\Support\Tenancy;

use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\ColumnDefinition;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Pomocníci pro migrace firemních tabulek (ADR 0038).
 */
final class CompanyTable
{
    private const CURRENT_COMPANY = "nullif(current_setting('app.company_id', true), '')::uuid";

    /** Spojení, kterým aplikace zapisuje technické logy. */
    private const LOG_CONNECTION = 'pgsql_log';

    /** Spojení role pro mazání po retenci: obchází RLS, ale není vlastník schématu (ADR 0035). */
    private const RETENTION_CONNECTION = 'pgsql_retention';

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
        $tenant = self::tenant($db, $column);
        // Zápis jen uvnitř `Actions::run` a jen do firmy, za kterou akce běží (ADR 0035).
        $write = sprintf("%s and %s::text = current_setting('app.in_action', true)", $tenant, $db->getQueryGrammar()->wrap($column));

        self::policies($db, $table, [
            'select' => ['using' => $tenant],
            'insert' => ['check' => $write],
            'update' => ['using' => $tenant, 'check' => $write],
            'delete' => ['using' => $write],
        ]);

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
        $db->statement(sprintf('create trigger require_action_for_delete before delete on %s for each statement execute function require_action_for_delete()', $db->getQueryGrammar()->wrapTable($table)));
    }

    /**
     * RLS pro technický log, který aplikace zapisuje mimo `Actions::run` spojením
     * `pgsql_log` (ADR 0035). Firma záznamu je firma z `CompanyContext` na tom spojení:
     * - číst jde jen záznamy firmy v kontextu, záznamy bez firmy (evaly) aplikace nevidí;
     * - zapsat jde jen záznam firmy v kontextu, bez kontextu jen záznam bez firmy;
     * - měnit ani mazat aplikace nesmí vůbec (chyba, ne tichá nula);
     * - číst a mazat napříč firmami smí jen retenční role (spojení `pgsql_retention`).
     */
    public static function enableLogRls(string $table, ?string $connection = null): void
    {
        $db = DB::connection($connection);
        $quoted = $db->getQueryGrammar()->wrapTable($table);
        $column = $db->getQueryGrammar()->wrap('company_id');

        self::policies($db, $table, [
            'select' => ['using' => self::tenant($db, 'company_id')],
            'insert' => ['check' => sprintf('%s is not distinct from %s', $column, self::CURRENT_COMPANY)],
        ]);

        $db->statement(sprintf('revoke update, delete on %s from %s', $quoted, self::role($db, self::LOG_CONNECTION)));
        $db->statement(sprintf('grant select, delete on %s to %s', $quoted, self::role($db, self::RETENTION_CONNECTION)));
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

    private static function tenant(Connection $db, string $column): string
    {
        return sprintf('%s = %s', $db->getQueryGrammar()->wrap($column), self::CURRENT_COMPANY);
    }

    /**
     * Role, pod kterou se spojení přihlašuje (i když je zadané přes `DB_*_URL`).
     * Spojení se kvůli tomu neotevírá.
     */
    private static function role(Connection $db, string $connection): string
    {
        $username = DB::connection($connection)->getConfig('username');

        if (! is_string($username) || $username === '') {
            throw new LogicException("Spojení {$connection} nemá nastavenou roli.");
        }

        return $db->getQueryGrammar()->wrap($username);
    }
}
