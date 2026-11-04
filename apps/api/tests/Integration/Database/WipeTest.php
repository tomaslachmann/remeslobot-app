<?php

use App\Support\Tenancy\Connections;
use App\Support\Tenancy\Roles;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\CistaDatabaze;

// `db:wipe` a `migrate:fresh` mažou i funkce schématu aplikace (#377), jinak by je migrace
// přes `create or replace function` převzaly i se starými granty a návratovým typem.
uses(CistaDatabaze::class);

const PRICE_POINT_COUNTS = 'subscription_price_point_counts(text)';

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

function canExecute(string $role, string $function): bool
{
    return DB::connection(Connections::OWNER)->scalar('select has_function_privilege(?, ?, ?)', [$role, $function, 'execute']);
}

it('db:wipe smaže funkce aplikace i triggerové, funkce rozšíření nechá', function () {
    $extension = publicRoutines(fromExtension: true);
    expect($extension)->not->toBe([])
        ->and(publicRoutines(fromExtension: false))->toHaveKeys(['notify_insert()', PRICE_POINT_COUNTS]);

    try {
        Artisan::call('db:wipe', ['--database' => Connections::OWNER, '--force' => true]);

        expect(publicRoutines(fromExtension: false))->toBe([])
            ->and(publicRoutines(fromExtension: true))->toBe($extension);
    } finally {
        Artisan::call('migrate', ['--database' => Connections::OWNER, '--force' => true]);
    }
});

it('po migrate:fresh platí funkce přesně podle migrací', function (string $staleDefinition) {
    $owner = DB::connection(Connections::OWNER);
    // Stav po starší verzi migrace: funkce zůstala z minulého běhu s jiným grantem či výstupem.
    $owner->unprepared($staleDefinition);
    $before = publicRoutines(fromExtension: false);

    Artisan::call('migrate:fresh', ['--database' => Connections::OWNER, '--force' => true]);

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
