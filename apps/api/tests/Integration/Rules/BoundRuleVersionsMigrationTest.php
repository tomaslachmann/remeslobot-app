<?php

use App\Support\Tenancy\Connections;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\Akce\VlozRadek;
use Tests\Support\CistaDatabaze;
use Tests\Support\Database\OwnerMigration;
use Tests\Support\Firmy;
use Tests\Support\Rules;

/*
 * Migrace konečných mezí platnosti verzí dohod (#468): jde nahoru, dolů a zase nahoru a rollback
 * vrátí původní CHECK z #259, který dolní mez `-infinity` pustí.
 */

uses(CistaDatabaze::class);

const BOUND_RULE_VERSIONS = '2026_11_15_000000_bound_rule_versions';

it('migrace jde dolů a zase nahoru; dolů pustí -infinity jako #259, nahoru ho odmítne', function () {
    $a = Firmy::vytvor('Hájek podlahy');
    $insert = fn (string $range) => Rules::run($a, new VlozRadek('rule_versions', Rules::row($a, Rules::identity($a), 'tone', 'Věta.', $range)));
    $insert('[2026-11-01 00:00+00,)');

    try {
        OwnerMigration::down(BOUND_RULE_VERSIONS);
        $insert('[-infinity,)');
        expect(Rules::count($a))->toBe(2);
        DB::connection(Connections::OWNER)->table('rule_versions')->whereRaw('not isfinite(lower(valid_during))')->delete();

        OwnerMigration::up(BOUND_RULE_VERSIONS);
        expect(fn () => $insert('[-infinity,)'))->toThrow(QueryException::class, 'rule_versions_valid_during_check');
        $insert('[2026-11-02 00:00+00,2026-11-03 00:00+00)');
        expect(Rules::count($a))->toBe(2);
    } finally {
        if (! DB::connection(Connections::OWNER)->scalar("select pg_get_constraintdef(oid) like '%isfinite%' from pg_constraint where conname = 'rule_versions_valid_during_check'")) {
            DB::connection(Connections::OWNER)->table('rule_versions')->delete();
            OwnerMigration::up(BOUND_RULE_VERSIONS);
        }
    }
});
