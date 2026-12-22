<?php

use App\Domain\Subscriptions\Periods\Month\MonthlyBilling;
use App\Domain\Subscriptions\Periods\Year\YearlyBilling;
use App\Domain\Subscriptions\Plans\Assistant\AssistantPlan;
use Carbon\CarbonImmutable;

/*
 * Období platby a cenové body tarifu Parťák (vize §9, `docs/vize/cena-pilotu.md` §5.2).
 */

it('období trvá kalendářní měsíc nebo rok v pásmu začátku', function (string $start, string $month, string $year) {
    $from = CarbonImmutable::parse($start);

    expect((new MonthlyBilling)->endsAt($from)->toIso8601String())->toBe($month)
        ->and((new YearlyBilling)->endsAt($from)->toIso8601String())->toBe($year);
})->with([
    'přes změnu času' => ['2026-10-20 10:00 Europe/Prague', '2026-11-20T10:00:00+01:00', '2027-10-20T10:00:00+02:00'],
    'konec měsíce' => ['2027-01-31 10:00 Europe/Prague', '2027-02-28T10:00:00+01:00', '2028-01-31T10:00:00+01:00'],
    'přestupný den' => ['2028-02-29 10:00 Europe/Prague', '2028-03-29T10:00:00+02:00', '2029-02-28T10:00:00+01:00'],
]);

it('měsíc stojí jednu měsíční cenu, rok deset', function () {
    expect((new MonthlyBilling)->price(49_900))->toBe(49_900)
        ->and((new YearlyBilling)->price(49_900))->toBe(499_000);
});

it('tarif Parťák: tři cenové body pilotu a měsíční strop doplatku 200 Kč', function () {
    $plan = new AssistantPlan;

    expect($plan->pricePoints())->toBe([39_000, 69_000, 99_000])
        ->and($plan->defaultOverageCap())->toBe(20_000);
});
