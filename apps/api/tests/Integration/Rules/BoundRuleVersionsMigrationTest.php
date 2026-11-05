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

it('rollback vrátí CHECK z #259 a opětovná migrace odmítne -infinity', function () {
    $a = Firmy::vytvor('Hájek podlahy');
    $insert = fn (string $range) => Rules::run($a, new VlozRadek('rule_versions', Rules::row($a, Rules::identity($a), 'tone', 'Věta.', $range)));
    $insert('[2026-11-01 00:00+00,)');

    OwnerMigration::down(BOUND_RULE_VERSIONS);
    try {
        foreach (['[2026-11-01 00:00+00,)', '[2026-11-01 00:00+00,2026-11-02 00:00+00)', '[-infinity,)'] as $range) {
            $insert($range);
        }
        foreach (['empty', '(2026-11-01 00:00+00,2026-11-02 00:00+00)', '[2026-11-01 00:00+00,2026-11-02 00:00+00]', '(,2026-11-02 00:00+00)'] as $range) {
            expect(fn () => $insert($range))->toThrow(QueryException::class, 'rule_versions_valid_during_check');
        }
        expect(Rules::count($a))->toBe(4);
    } finally {
        DB::connection(Connections::OWNER)->table('rule_versions')->whereRaw('not isfinite(lower(valid_during))')->delete();
        OwnerMigration::up(BOUND_RULE_VERSIONS);
    }

    expect(fn () => $insert('[-infinity,)'))->toThrow(QueryException::class, 'rule_versions_valid_during_check');
    $insert('[2026-11-02 00:00+00,2026-11-03 00:00+00)');
    expect(Rules::count($a))->toBe(4);
});
