<?php

use App\Domain\Documents\Totals\DocumentTotals;
use App\Domain\Documents\Totals\LineItem;
use App\Domain\Documents\Totals\PaymentMethod;
use App\Domain\Documents\VatRates\VatRateSchedule;
use App\Support\Time\LocalDate;

/*
 * Obecná mez zaokrouhlení k úhradě (#1537): sleva jako záporná položka dá dobropisu rozdíl zaokrouhlení přesně jednotku.
 */

it('dobropis faktury se zápornou položkou slevy se vejde do meze: hotově rozdíl přesně jedna koruna', function () {
    $before = [new LineItem('1', 20000, 'non_payer'), new LineItem('1', -9950, 'non_payer')];
    $correction = DocumentTotals::correction($before, [new LineItem('-1', 20000, 'non_payer')], 'net', LocalDate::fromString('2026-11-05'), PaymentMethod::Cash, new VatRateSchedule([]));

    expect($correction->total)->toBe(-20000)
        ->and($correction->payable)->toBe(-20100)
        ->and(PaymentMethod::Cash->fitsRounding($correction->total, $correction->payable))->toBeTrue();
});

it('mez je nejvýš jednotka a násobek jednotky', function (PaymentMethod $method, int $total, int $payable, bool $fits) {
    expect($method->fitsRounding($total, $payable))->toBe($fits);
})->with([
    'hotově o korunu' => [PaymentMethod::Cash, 10000, 10100, true],
    'hotově o korunu dolů' => [PaymentMethod::Cash, -10000, -10100, true],
    'hotově přes korunu' => [PaymentMethod::Cash, 9999, 10100, false],
    'hotově s haléři' => [PaymentMethod::Cash, 10050, 10050, false],
    'převodem o haléř' => [PaymentMethod::Cashless, 10050, 10051, true],
    'převodem o dva haléře' => [PaymentMethod::Cashless, 10050, 10052, false],
]);
