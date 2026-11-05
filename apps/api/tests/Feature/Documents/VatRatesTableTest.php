<?php

use App\Domain\Actions\Rejection;
use App\Domain\Documents\VatRates\VatRateSchedule;
use App\Support\Tenancy\Connections;
use App\Support\Tenancy\Roles;
use App\Support\Time\LocalDate;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\TablePrivileges;

/*
 * Tabulka `vat_rates` z komentáře v #46: sdílená data, `code`, `rate_bp`, `valid_during daterange`,
 * výběr sazby podle DUZP, naplněná aktuálními sazbami.
 */

/**
 * Zápis vlastníka se v testu commitne a `vat_rates` úklid nečistí, proto transakce s rollbackem.
 * Čtení musí jít tímtéž spojením, aplikační role necommitnutý řádek nevidí.
 */
function withRatesRolledBack(Closure $test): void
{
    $owner = DB::connection(Connections::OWNER);
    $default = DB::getDefaultConnection();
    $owner->beginTransaction();
    DB::setDefaultConnection(Connections::OWNER);

    try {
        $test($owner);
    } finally {
        DB::setDefaultConnection($default);
        $owner->rollBack();
    }
}

it('je naplněná aktuálními sazbami a vybírá podle dne plnění', function () {
    $rates = VatRateSchedule::fromTable();

    expect($rates->rateBp('standard', LocalDate::fromString('2026-11-05')))->toBe(2100)
        ->and($rates->rateBp('reduced', LocalDate::fromString('2026-11-05')))->toBe(1200)
        ->and($rates->rateBp('reduced', LocalDate::fromString('2024-01-01')))->toBe(1200)
        ->and($rates->rateBp('reduced', LocalDate::fromString('2023-12-31')))->toBe(1500)
        ->and(fn () => $rates->rateBp('reduced', LocalDate::fromString('2012-12-31')))->toThrow(Rejection::class, 'neexistuje');
});

it('z tabulky čte uzavřenou platnost s vyloučeným koncem', function () {
    withRatesRolledBack(function (Connection $owner) {
        $owner->table('vat_rates')->insert(['code' => 'old', 'rate_bp' => 1000, 'valid_during' => '[2015-01-01,2024-01-01)']);

        $rates = VatRateSchedule::fromTable();

        expect($rates->rateBp('old', LocalDate::fromString('2023-12-31')))->toBe(1000)
            ->and(fn () => $rates->rateBp('old', LocalDate::fromString('2024-01-01')))->toThrow(Rejection::class);
    });
});

it('je sdílená: bez RLS a bez firmy, aplikace ji smí jen číst', function () {
    $rls = DB::connection(Connections::OWNER)->selectOne("select relrowsecurity from pg_class where oid = 'vat_rates'::regclass");

    expect($rls->relrowsecurity)->toBeFalse()
        ->and(TablePrivileges::for(Roles::APP, 'vat_rates'))->not->toContain('insert', 'update', 'delete', 'truncate')
        ->and(TablePrivileges::for(Roles::APP, 'vat_rates'))->toContain('select')
        ->and(fn () => DB::table('vat_rates')->insert(['code' => 'x', 'rate_bp' => 1, 'valid_during' => '[2030-01-01,)']))->toThrow(QueryException::class, 'permission denied');
});

it('databáze odmítne překryv, nesmyslnou sazbu a neomezený začátek', function (array $row, string $constraint) {
    expect(fn () => DB::connection(Connections::OWNER)->table('vat_rates')->insert($row))->toThrow(QueryException::class, $constraint);
})->with([
    'překryv téhož kódu' => [['code' => 'standard', 'rate_bp' => 2300, 'valid_during' => '[2030-01-01,)'], 'vat_rates_no_overlap'],
    'záporná sazba' => [['code' => 'x', 'rate_bp' => -1, 'valid_during' => '[2030-01-01,)'], 'vat_rates_rate_bp_check'],
    'sazba 100 % a víc' => [['code' => 'x', 'rate_bp' => 10000, 'valid_during' => '[2030-01-01,)'], 'vat_rates_rate_bp_check'],
    'bez začátku' => [['code' => 'x', 'rate_bp' => 2100, 'valid_during' => '(,2030-01-01)'], 'vat_rates_valid_during_check'],
    'nekonečný konec' => [['code' => 'x', 'rate_bp' => 2100, 'valid_during' => '[2030-01-01,infinity)'], 'vat_rates_valid_during_check'],
]);

it('změna sazby navazuje bez překryvu a platí podle dne plnění', function () {
    withRatesRolledBack(function (Connection $owner) {
        $owner->statement("update vat_rates set valid_during = '[2013-01-01,2030-01-01)' where code = 'standard'");
        $owner->table('vat_rates')->insert(['code' => 'standard', 'rate_bp' => 2300, 'valid_during' => '[2030-01-01,)']);

        $rates = VatRateSchedule::fromTable();

        expect($rates->rateBp('standard', LocalDate::fromString('2029-12-31')))->toBe(2100)
            ->and($rates->rateBp('standard', LocalDate::fromString('2030-01-01')))->toBe(2300);
    });
});

it('zápisy v testech po sobě v tabulce nic nenechají', function () {
    expect(DB::table('vat_rates')->orderBy('code')->orderBy('rate_bp')->pluck('rate_bp', 'valid_during')->all())->toBe([
        '[2024-01-01,)' => 1200,
        '[2013-01-01,2024-01-01)' => 1500,
        '[2013-01-01,)' => 2100,
    ]);
});
