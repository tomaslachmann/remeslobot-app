<?php

use App\Domain\Actions\Rejection;
use App\Domain\Documents\VatModes\VatModes;
use App\Domain\Documents\VatRates\VatRateSchedule;
use App\Support\Registry\Named;
use App\Support\Registry\NamedRegistry;
use App\Support\Time\LocalDate;

function modeRates(): VatRateSchedule
{
    return new VatRateSchedule([
        ['code' => 'reduced', 'rate_bp' => 1500, 'valid_from' => '2013-01-01', 'valid_until' => '2024-01-01'],
        ['code' => 'reduced', 'rate_bp' => 1200, 'valid_from' => '2024-01-01', 'valid_until' => null],
    ]);
}

it('registruje právě režimy z ADR 0039', function () {
    expect(VatModes::registered()->names())->toBe(['standard', 'reverse_charge_92e', 'exempt', 'non_payer']);
});

it('standard vybírá sazbu podle dne plnění včetně hranice změny', function (string $date, int $rateBp) {
    expect(VatModes::registered()->get('standard')->rateBp('reduced', LocalDate::fromString($date), modeRates()))->toBe($rateBp);
})->with([
    'poslední den staré sazby' => ['2023-12-31', 1500],
    'první den nové sazby' => ['2024-01-01', 1200],
]);

it('sazba, která v ten den neplatí, je odmítnutí s kódem', function (string $code, string $date) {
    try {
        VatModes::registered()->get('standard')->rateBp($code, LocalDate::fromString($date), modeRates());
        $this->fail('Sazba měla být odmítnutá.');
    } catch (Rejection $rejection) {
        expect($rejection->reasonCode)->toBe('vat_rate_not_found')
            ->and($rejection->getMessage())->toBe('Sazba DPH pro tento den plnění neplatí.')
            ->and($rejection->data)->toBe(['vat_code' => $code, 'taxable_date' => $date]);
    }
})->with([
    'před platností' => ['reduced', '2012-12-31'],
    'neznámý kód' => ['super', '2026-11-05'],
]);

it('standard bez kódu sazby je chyba volajícího', function () {
    expect(fn () => VatModes::registered()->get('standard')->rateBp(null, LocalDate::fromString('2026-11-05'), modeRates()))
        ->toThrow(InvalidArgumentException::class, 'potřebuje kód sazby');
});

it('režim bez DPH má sazbu 0 a kód sazby u něj je chyba volajícího', function (string $mode) {
    $module = VatModes::registered()->get($mode);
    $date = LocalDate::fromString('2026-11-05');

    expect($module->rateBp(null, $date, modeRates()))->toBe(0)
        ->and(fn () => $module->rateBp('reduced', $date, modeRates()))->toThrow(InvalidArgumentException::class, 'nemá sazbu');
})->with(['reverse_charge_92e', 'exempt', 'non_payer']);

it('text na doklad má jen přenesená daňová povinnost', function () {
    $modes = VatModes::registered();

    expect($modes->get('reverse_charge_92e')->notice())->toContain('Daň odvede zákazník')->toContain('§ 92e')
        ->and($modes->get('standard')->notice())->toBeNull()
        ->and($modes->get('exempt')->notice())->toBeNull()
        ->and($modes->get('non_payer')->notice())->toBeNull();
});

it('cenu s DPH odmítá jen přenesená daňová povinnost', function (string $mode, bool $allows) {
    expect(VatModes::registered()->get($mode)->allowsGrossPrices())->toBe($allows);
})->with([
    ['standard', true],
    ['reverse_charge_92e', false],
    ['exempt', true],
    ['non_payer', true],
]);

it('na tištěném dokladu má sazbu jen standard; režimy bez daně ji nemají a rozliší je popis', function (string $mode, ?string $rate, ?string $label) {
    $module = VatModes::registered()->get($mode);

    expect($module->printedRate(2100))->toBe($rate)
        ->and($module->printedLabel())->toBe($label);
})->with([
    ['standard', '21 %', null],
    ['reverse_charge_92e', null, 'přenesená daňová povinnost'],
    ['exempt', null, 'osvobozeno od DPH'],
    ['non_payer', null, null],
]);

it('neznámý režim je chyba, ne tichá nula', function () {
    expect(fn () => VatModes::registered()->get('zero'))->toThrow(LogicException::class, 'zero');
});

it('číslice ve jméně povolí jen registr režimů, výchozí tvar je dál odmítá', function () {
    $module = new class implements Named
    {
        public function name(): string
        {
            return 'mode_92e';
        }
    };
    $registry = fn () => new class([$module]) extends NamedRegistry
    {
        protected function kind(): string
        {
            return 'Testovací modul';
        }

        protected function type(): string
        {
            return Named::class;
        }
    };

    expect($registry)->toThrow(LogicException::class, 'mode_92e')
        ->and(preg_match('/'.VatModes::NAME_PATTERN.'/', 'mode_92e'))->toBe(1)
        ->and(preg_match('/'.VatModes::NAME_PATTERN.'/', 'Mode-92e'))->toBe(0)
        ->and(preg_match('/'.VatModes::NAME_PATTERN.'/', 'mode-92e'))->toBe(0);
});
