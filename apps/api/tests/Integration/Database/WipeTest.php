<?php

use App\Support\Tenancy\Connections;
use App\Support\Tenancy\Roles;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\CistaDatabaze;

// `db:wipe` a `migrate:fresh` mažou i funkce schématu aplikace (#377), jinak by je migrace
// přes `create or replace function` převzaly i se starými granty a návratovým typem.
uses(CistaDatabaze::class);

const PRICE_POINT_COUNTS = 'subscription_price_point_counts(text)';

// Aplikace dnes procedury, agregace ani okenní funkce nemá; test je zakládá, aby wipe nezúžil
// druh rutin. Okenní funkce jde založit i v SQL, smysl má jen v C.
const PROBE_PROCEDURE = 'wipe_probe_procedure()';
const PROBE_AGGREGATE = 'wipe_probe_aggregate(integer)';
const PROBE_WINDOW = 'wipe_probe_window()';
const OTHER_SCHEMA = 'wipe_other';
const DEPENDENT_VIEW = 'create view '.OTHER_SCHEMA.".v as select * from public.subscription_price_point_counts('basic');";
const VIEW_DEPENDS = 'view '.OTHER_SCHEMA.'.v depends on function '.PRICE_POINT_COUNTS;

/**
 * Funkce ve schématu aplikace jako signatura => oid: jen funkce rozšíření, nebo jen ostatní.
 *
 * @return array<string, int>
 */
function publicRoutines(bool $fromExtension): array
{
    $rows = DB::connection(Connections::OWNER)->select(<<<'SQL'
        select p.oid::regprocedure::text as signature, p.oid::bigint as oid
        from pg_proc p
        where p.pronamespace = 'public'::regnamespace
          and exists (
              select from pg_depend d
              where d.classid = 'pg_proc'::regclass and d.objid = p.oid and d.deptype = 'e'
          ) = ?
        SQL, [$fromExtension]);

    return array_map(intval(...), array_column($rows, 'oid', 'signature'));
}

/** @return list<string> */
function publicTables(): array
{
    $rows = DB::connection(Connections::OWNER)->select("select tablename from pg_tables where schemaname = 'public' order by tablename");

    return array_column($rows, 'tablename');
}

/**
 * Pustí test se schématem mimo rozsah wipe, jehož objekt visí na funkci aplikace.
 */
function withOtherSchema(string $dependent, Closure $test): void
{
    $owner = DB::connection(Connections::OWNER);
    // Zbytek po přerušeném běhu by jinak shodil `create schema` i každý další wipe.
    $owner->unprepared('drop schema if exists '.OTHER_SCHEMA." cascade;\ncreate schema ".OTHER_SCHEMA.";\n".$dependent);

    try {
        $test();
    } finally {
        $owner->statement('drop schema if exists '.OTHER_SCHEMA.' cascade');
        // Selhaný wipe nechá databázi celou; `migrate` ji doplní, jen kdyby wipe atomický nebyl.
        Artisan::call('migrate', ['--database' => Connections::OWNER, '--force' => true]);
    }
}

function canExecute(string $role, string $function): bool
{
    return DB::connection(Connections::OWNER)->scalar('select has_function_privilege(?, ?, ?)', [$role, $function, 'execute']);
}

it('db:wipe smaže funkce aplikace i triggerové, procedury, agregace a okenní, funkce rozšíření nechá', function () {
    $owner = DB::connection(Connections::OWNER);
    $owner->unprepared('create or replace procedure '.PROBE_PROCEDURE." language sql as 'select 1';\n"
        .'create or replace aggregate '.PROBE_AGGREGATE." (sfunc = int4pl, stype = integer);\n"
        .'create or replace function '.PROBE_WINDOW." returns integer window language sql as 'select 1';");
    $extension = publicRoutines(fromExtension: true);
    expect($extension)->not->toBe([])
        ->and(publicRoutines(fromExtension: false))
        ->toHaveKeys(['notify_insert()', PRICE_POINT_COUNTS, PROBE_PROCEDURE, PROBE_AGGREGATE, PROBE_WINDOW]);

    try {
        Artisan::call('db:wipe', ['--database' => Connections::OWNER, '--force' => true]);

        expect(publicRoutines(fromExtension: false))->toBe([])
            ->and(publicRoutines(fromExtension: true))->toBe($extension);
    } finally {
        $owner->statement('drop routine if exists '.PROBE_PROCEDURE.', '.PROBE_AGGREGATE.', '.PROBE_WINDOW);
        Artisan::call('migrate', ['--database' => Connections::OWNER, '--force' => true]);
    }
});

it('po migrate:fresh platí funkce přesně podle migrací', function (string $staleDefinition) {
    $owner = DB::connection(Connections::OWNER);
    // Úklid níž se řídí tím, jestli je zapsaná každá migrace, ne jménem té, která funkci zakládá:
    // přesun funkce do jiné migrace ho tak nevypne. Podmínku hlídají pojistky v obou směrech:
    // neprázdný seznam proti „vždy true“ (úklid by se vypnul), platnost na zmigrované DB proti
    // „vždy false“ (úklid by smazal funkci, kterou `migrate` už nezaloží).
    $files = array_keys(app('migrator')->getMigrationFiles(database_path('migrations')));
    $migrated = fn () => Schema::connection(Connections::OWNER)->hasTable('migrations')
        && array_diff($files, $owner->table('migrations')->pluck('migration')->all()) === [];
    expect($files)->not->toBe([])
        ->and($migrated())->toBeTrue();
    // Stav po starší verzi migrace: funkce zůstala z minulého běhu s jiným grantem či výstupem.
    $owner->unprepared($staleDefinition);
    $before = publicRoutines(fromExtension: false);

    try {
        Artisan::call('migrate:fresh', ['--database' => Connections::OWNER, '--force' => true]);
    } catch (Throwable $e) {
        // Zastaralá funkce by shodila `migrate` dalších testů (#389), když některá migrace není
        // zapsaná: wipe atomický nebyl a tabulky zmizely, nebo wipe funkce nesmazal a `migrate`
        // spadl právě na ní. Selhal-li wipe atomicky, databáze zůstala celá i se zastaralou
        // funkcí a spraví ji až další wipe, tedy další běh tohoto testu; integrační testy,
        // které funkci volají (`tests/Integration/Subscriptions`), do té doby samostatně padají.
        // Vrátit ji sem by znamenalo zopakovat definici a granty z migrace.
        if (! $migrated()) {
            $owner->statement('drop function if exists '.PRICE_POINT_COUNTS);
            Artisan::call('migrate', ['--database' => Connections::OWNER, '--force' => true]);
        }

        throw $e;
    }

    $after = publicRoutines(fromExtension: false);
    expect(array_keys($after))->toEqualCanonicalizing(array_keys($before))
        ->and(array_intersect_assoc($after, $before))->toBe([], 'Funkce přežila migrate:fresh.')
        ->and($owner->scalar('select pg_get_function_result(?::regprocedure)', [PRICE_POINT_COUNTS]))
        ->toBe('TABLE(price_point bigint, subscriptions bigint)')
        ->and(canExecute(Roles::RETENTION, PRICE_POINT_COUNTS))->toBeFalse()
        ->and(canExecute(Roles::APP, PRICE_POINT_COUNTS))->toBeTrue()
        ->and(DB::select('select * from subscription_price_point_counts(?)', ['basic']))->toBe([]);
})->with([
    'starý grant' => ['grant execute on function '.PRICE_POINT_COUNTS.' to '.Roles::RETENTION],
    'starý návratový typ' => [
        'drop function '.PRICE_POINT_COUNTS.";\n"
        .'create function '.PRICE_POINT_COUNTS." returns integer language sql as 'select 1';",
    ],
]);

it('db:wipe nesmaže potichu objekt mimo schéma aplikace, který visí na její funkci', function (string $dependent, string $describedAs, string $stillExists) {
    withOtherSchema($dependent, function () use ($describedAs, $stillExists) {
        expect(fn () => Artisan::call('db:wipe', ['--database' => Connections::OWNER, '--force' => true]))
            ->toThrow(QueryException::class, $describedAs.' depends on function '.PRICE_POINT_COUNTS)
            ->and(DB::connection(Connections::OWNER)->scalar($stillExists))->toBeTrue()
            ->and(publicRoutines(fromExtension: false))->toHaveKey(PRICE_POINT_COUNTS);
    });
})->with([
    'pohled' => [
        DEPENDENT_VIEW,
        'view '.OTHER_SCHEMA.'.v',
        "select to_regclass('".OTHER_SCHEMA.".v') is not null",
    ],
    'RLS politika' => [
        'create table '.OTHER_SCHEMA.".t (id integer);\n"
        .'alter table '.OTHER_SCHEMA.".t enable row level security;\n"
        .'create policy only_basic on '.OTHER_SCHEMA.'.t as restrictive '
        ."using (exists (select from public.subscription_price_point_counts('basic')));",
        'policy only_basic on table '.OTHER_SCHEMA.'.t',
        "select exists (select from pg_policies where schemaname = '".OTHER_SCHEMA."' and policyname = 'only_basic')",
    ],
]);

it('selhaný wipe nechá databázi beze změny i s tabulkou migrací a další migrate:fresh spadne stejně', function () {
    withOtherSchema(DEPENDENT_VIEW, function () {
        $tables = publicTables();
        $fresh = fn () => Artisan::call('migrate:fresh', ['--database' => Connections::OWNER, '--force' => true]);

        expect($tables)->toContain('migrations')
            ->and($fresh)->toThrow(QueryException::class, VIEW_DEPENDS)
            ->and(publicTables())->toBe($tables)
            ->and($fresh)->toThrow(QueryException::class, VIEW_DEPENDS)
            ->and(publicTables())->toBe($tables);
    });
});
