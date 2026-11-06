<?php

use App\Domain\Company\Company;
use App\Support\Tenancy\Connections;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\Actions\InsertRow;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Database\OwnerMigration;
use Tests\Support\Rules;

/*
 * Migrace konečných mezí platnosti verzí dohod (#468): jde nahoru, dolů a zase nahoru, rollback
 * vrátí původní CHECK z #259 a nad daty, která nový CHECK nepustí, se zastaví bez poloviční změny.
 */

uses(CleanDatabase::class);

const BOUND_RULE_VERSIONS = '2026_11_15_000000_bound_rule_versions';
const VALID_DURING_CHECK = 'rule_versions_valid_during_check';

function insertRuleVersion(Company $company, string $range): string
{
    $row = Rules::row($company, Rules::identity($company), 'tone', 'Věta.', $range);
    Rules::run($company, new InsertRow('rule_versions', $row));

    return $row['id'];
}

/** Kontroly po rollbacku. Potom smaže, co po něm vzniklo, a migraci vrátí, ať test spadne na své chybě. */
function whileBoundRuleVersionsRolledBack(Closure $checks): void
{
    $owner = DB::connection(Connections::OWNER);
    $before = $owner->table('rule_versions')->pluck('id')->all();
    OwnerMigration::down(BOUND_RULE_VERSIONS);

    try {
        $checks();
    } finally {
        $owner->table('rule_versions')->whereNotIn('id', $before)->delete();
        OwnerMigration::up(BOUND_RULE_VERSIONS);
    }
}

it('rollback vrátí CHECK z #259 a opětovná migrace odmítne -infinity', function () {
    $a = Companies::create('Hájek podlahy');
    insertRuleVersion($a, '[2026-11-01 00:00+00,)');

    whileBoundRuleVersionsRolledBack(function () use ($a) {
        foreach (['[2026-11-01 00:00+00,)', '[2026-11-01 00:00+00,2026-11-02 00:00+00)', '[-infinity,)', '[2026-11-01 00:00+00,infinity)'] as $range) {
            insertRuleVersion($a, $range);
        }
        foreach (['empty', '(2026-11-01 00:00+00,2026-11-02 00:00+00)', '[2026-11-01 00:00+00,2026-11-02 00:00+00]', '(,2026-11-02 00:00+00)'] as $range) {
            expect(fn () => insertRuleVersion($a, $range))->toThrow(QueryException::class, VALID_DURING_CHECK);
        }
        expect(Rules::count($a))->toBe(5);
    });

    expect(Rules::count($a))->toBe(1)
        ->and(fn () => insertRuleVersion($a, '[-infinity,)'))->toThrow(QueryException::class, VALID_DURING_CHECK);
    insertRuleVersion($a, '[2026-11-02 00:00+00,2026-11-03 00:00+00)');
    expect(Rules::count($a))->toBe(2);
});

it('migrace se nad neplatným řádkem zastaví, řádek nechá a CHECK z #259 dál platí', function () {
    $a = Companies::create('Hájek podlahy');

    whileBoundRuleVersionsRolledBack(function () use ($a) {
        $invalid = insertRuleVersion($a, '[-infinity,)');

        expect(fn () => OwnerMigration::up(BOUND_RULE_VERSIONS))->toThrow(QueryException::class, VALID_DURING_CHECK)
            ->and(Rules::version($a, $invalid)->valid_from)->toBe('-infinity')
            ->and(fn () => insertRuleVersion($a, 'empty'))->toThrow(QueryException::class, VALID_DURING_CHECK);
    });

    expect(fn () => insertRuleVersion($a, '[-infinity,)'))->toThrow(QueryException::class, VALID_DURING_CHECK);
});
