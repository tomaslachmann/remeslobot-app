<?php

namespace Tests\Support\Database;

use App\Support\Tenancy\Connections;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\ConfigurationUrlParser;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Support\PojistkaTestovaciDatabaze;

/**
 * Vlastní testovací databáze pro každý proces `pest --parallel` (#188).
 *
 * Proces dostane `remeslobot_{token}_test` místo `remeslobot_test` pro všechna spojení
 * (aplikace, log, vlastník, retence), takže si procesy navzájem nemažou data a souběžné
 * testy se dvěma spojeními dál vidí jen svoji databázi. Databáze vzniká kopií šablony
 * `remeslobot_test_template`, na kterou se nikdo nepřipojí (ALLOW_CONNECTIONS false); šablona
 * vzniká jednou kopií `remeslobot_test`. Kopie převezme práva schématu a výchozí práva
 * z `docker/postgres/roles.sql`, ne práva na databázi: CONNECT mají role přes PUBLIC. Role jsou
 * společné celému serveru. Obsah kopie se hned smaže (`db:wipe`), schéma vytvoří migrace testů
 * jako v sériovém běhu. Kopie i šablona zůstávají do `docker compose down -v`.
 *
 * Vestavěnou paralelní databázi Laravelu vypíná `LARAVEL_PARALLEL_TESTING_WITHOUT_DATABASES`
 * v phpunit.xml: přepíná jen výchozí spojení a databázi zakládá aplikační rolí.
 */
final class ParallelDatabase
{
    /** Spojení, která proces přesměruje na svou databázi; všechna se před smazáním ověří. */
    private const CONNECTIONS = [Connections::APP, Connections::LOG, Connections::OWNER, Connections::RETENTION];

    /** Zámek (pg_advisory_lock v servisní databázi), pod kterým vzniká šablona. */
    private const TEMPLATE_LOCK = 188;

    /** Databáze z phpunit.xml (`DB_DATABASE`), ze které vzniká šablona. */
    private static ?string $source = null;

    private static bool $prepared = false;

    /** Před zavedením aplikace: přesměruje `DB_DATABASE` na databázi procesu. */
    public static function select(): void
    {
        $token = self::token();
        if ($token === null) {
            return;
        }
        self::$source ??= (string) $_SERVER['DB_DATABASE'];
        $database = self::nameFor(self::$source, $token);

        $_SERVER['DB_DATABASE'] = $_ENV['DB_DATABASE'] = $database;
        putenv("DB_DATABASE={$database}");
    }

    /** Po zavedení aplikace: jednou za proces založí čistou databázi procesu. */
    public static function prepare(): void
    {
        $token = self::token();
        if (self::$prepared || $token === null) {
            return;
        }
        $database = self::verify((string) self::$source, $token);
        $template = self::$source.'_template';
        // Správu databází dělá vlastník přes servisní databázi `postgres`.
        $admin = DB::build(['url' => null, 'database' => 'postgres', 'name' => 'parallel_admin'] + DB::connection(Connections::OWNER)->getConfig());
        try {
            self::ensureTemplate($admin, $template);
            self::statement($admin, 'drop database if exists '.$admin->getQueryGrammar()->wrap($database), $database,
                'Databázi procesu používá jiný běh testů v tomto projektu; paralelní běhy v jednom projektu nejdou souběžně.');
            $admin->statement('create database '.$admin->getQueryGrammar()->wrap($database).' template '.$admin->getQueryGrammar()->wrap($template));
        } finally {
            DB::purge('parallel_admin');
        }

        PojistkaTestovaciDatabaze::over();
        Artisan::call('db:wipe', ['--database' => Connections::OWNER, '--force' => true]);
        self::$prepared = true;
    }

    /**
     * Pojistka před mazáním: vrátí databázi procesu, jen když na ni míří všechna spojení,
     * i po rozparsování `DB_*_URL`, a když je zdrojem testovací databáze (`_test`).
     */
    public static function verify(string $source, string $token): string
    {
        $database = self::nameFor($source, $token);
        foreach (self::CONNECTIONS as $connection) {
            $config = (new ConfigurationUrlParser)->parseConfiguration((array) config("database.connections.{$connection}"));
            $configured = $config['database'] ?? null;

            if (! str_ends_with($source, '_test') || $configured !== $database) {
                throw new RuntimeException('Paralelní běh testů smí mazat jen databázi procesu '.$database.', spojení '.$connection.' ale míří na '.var_export($configured, true).'. Zkontroluj DB_*_URL v .env nebo v prostředí.');
            }
        }

        return $database;
    }

    private static function nameFor(string $source, string $token): string
    {
        return Str::beforeLast($source, '_test')."_{$token}_test";
    }

    /** Šablonu založí první proces; ostatní na ni počkají pod zámkem. */
    private static function ensureTemplate(Connection $admin, string $template): void
    {
        $admin->statement('select pg_advisory_lock(?)', [self::TEMPLATE_LOCK]);
        try {
            if ($admin->scalar('select exists (select from pg_database where datname = ?)', [$template]) === true) {
                return;
            }
            $grammar = $admin->getQueryGrammar();
            self::statement($admin, 'create database '.$grammar->wrap($template).' template '.$grammar->wrap((string) self::$source), (string) self::$source,
                'Šablona paralelního běhu vzniká jednou kopií této databáze a kopie potřebuje, aby k ní nebylo připojené nic jiného. Odpoj klienta, nebo počkej na konec sériového běhu, a pusť testy znovu.');
            $admin->statement('alter database '.$grammar->wrap($template).' with allow_connections false is_template true');
        } finally {
            $admin->statement('select pg_advisory_unlock(?)', [self::TEMPLATE_LOCK]);
        }
    }

    /** Příkaz, který potřebuje databázi bez jiných spojení; obsazenou vysvětlí i s tím, kdo ji drží. */
    private static function statement(Connection $admin, string $sql, string $database, string $hint): void
    {
        try {
            $admin->statement($sql);
        } catch (QueryException $e) {
            if ($e->getCode() !== '55006') {
                throw $e;
            }
            $holders = $admin->select("select coalesce(nullif(application_name, ''), '?') || ' (' || usename || ', ' || coalesce(client_addr::text, 'socket') || ')' as holder from pg_stat_activity where datname = ? and pid <> pg_backend_pid()", [$database]);

            throw new RuntimeException("K databázi {$database} je připojené: ".implode(', ', array_column($holders, 'holder')).". {$hint}", previous: $e);
        }
    }

    /** Číslo procesu `pest --parallel`; mimo paralelní běh null. */
    private static function token(): ?string
    {
        $token = $_SERVER['TEST_TOKEN'] ?? null;

        return empty($_SERVER['LARAVEL_PARALLEL_TESTING']) || ! is_scalar($token) || $token === '' ? null : (string) $token;
    }
}
