<?php

namespace Tests\Support\Database;

use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\PojistkaTestovaciDatabaze;

/**
 * Vlastní testovací databáze pro každý proces `pest --parallel` (#188).
 *
 * Proces dostane `remeslobot_{token}_test` místo `remeslobot_test` pro všechna spojení
 * (aplikace, log, vlastník, retence), takže si procesy navzájem nemažou data a souběžné
 * testy se dvěma spojeními dál vidí jen svoji databázi. Databáze vzniká kopií testovací
 * databáze (`TEMPLATE`), takže převezme práva schématu a výchozí práva z
 * `docker/postgres/roles.sql`; role jsou společné celému serveru. Obsah kopie se hned smaže
 * (`db:wipe`), schéma vytvoří migrace testů jako v sériovém běhu.
 *
 * Vestavěnou paralelní databázi Laravelu vypíná `LARAVEL_PARALLEL_TESTING_WITHOUT_DATABASES`
 * v phpunit.xml: přepíná jen výchozí spojení a databázi zakládá aplikační rolí.
 */
final class ParallelDatabase
{
    /** Databáze z phpunit.xml (`DB_DATABASE`), ze které se kopie dělají. */
    private static ?string $template = null;

    private static bool $prepared = false;

    /** Před zavedením aplikace: přesměruje `DB_DATABASE` na databázi procesu. */
    public static function select(): void
    {
        $token = self::token();
        if ($token === null) {
            return;
        }
        self::$template ??= (string) $_SERVER['DB_DATABASE'];
        $database = Str::beforeLast(self::$template, '_test')."_{$token}_test";

        $_SERVER['DB_DATABASE'] = $_ENV['DB_DATABASE'] = $database;
        putenv("DB_DATABASE={$database}");
    }

    /** Po zavedení aplikace: jednou za proces založí čistou databázi procesu. */
    public static function prepare(): void
    {
        if (self::$prepared || self::token() === null) {
            return;
        }
        $owner = DB::connection(Connections::OWNER);
        $database = $owner->getConfig('database');
        // Správu databází dělá vlastník přes servisní databázi `postgres`: kopírovaná
        // databáze nesmí mít během kopie jiná spojení.
        $admin = DB::build(['database' => 'postgres', 'name' => 'parallel_admin'] + $owner->getConfig());
        $grammar = $admin->getQueryGrammar();
        $admin->statement('drop database if exists '.$grammar->wrap($database).' with (force)');
        $admin->statement('create database '.$grammar->wrap($database).' template '.$grammar->wrap((string) self::$template));
        DB::purge('parallel_admin');

        PojistkaTestovaciDatabaze::over();
        Artisan::call('db:wipe', ['--database' => Connections::OWNER, '--force' => true]);
        self::$prepared = true;
    }

    /** Číslo procesu `pest --parallel`; mimo paralelní běh null. */
    private static function token(): ?string
    {
        $token = $_SERVER['TEST_TOKEN'] ?? null;

        return empty($_SERVER['LARAVEL_PARALLEL_TESTING']) || ! is_scalar($token) || $token === '' ? null : (string) $token;
    }
}
