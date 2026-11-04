<?php

use App\Domain\Subscriptions\Periods\Month\MonthlyBilling;
use App\Domain\Subscriptions\Periods\Year\YearlyBilling;
use App\Domain\Subscriptions\Plans\Assistant\AssistantPlan;
use App\Domain\Subscriptions\PricePoints\RandomPricePointDraw;
use Carbon\CarbonImmutable;

/*
 * Období platby a cenové body tarifu Parťák (vize §9, `docs/vize/cena-pilotu.md` §5.2):
 * roční platba jsou dva měsíce zdarma, tedy deset měsíčních cen.
 */

it('cena za období z měsíční ceny cenového bodu, v haléřích bez DPH', function (int $monthly, int $month, int $year) {
    expect((new MonthlyBilling)->price($monthly))->toBe($month)
        ->and((new YearlyBilling)->price($monthly))->toBe($year);
})->with([
    '390 Kč' => [39_000, 39_000, 390_000],
    '690 Kč' => [69_000, 69_000, 690_000],
    '990 Kč' => [99_000, 99_000, 990_000],
]);

it('období trvá kalendářní měsíc nebo rok v pásmu začátku', function (string $start, string $month, string $year) {
    $from = CarbonImmutable::parse($start);

    expect((new MonthlyBilling)->endsAt($from)->toIso8601String())->toBe($month)
        ->and((new YearlyBilling)->endsAt($from)->toIso8601String())->toBe($year);
})->with([
    'přes změnu času' => ['2026-10-20 10:00 Europe/Prague', '2026-11-20T10:00:00+01:00', '2027-10-20T10:00:00+02:00'],
    'konec měsíce' => ['2027-01-31 10:00 Europe/Prague', '2027-02-28T10:00:00+01:00', '2028-01-31T10:00:00+01:00'],
    'přestupný den' => ['2028-02-29 10:00 Europe/Prague', '2028-03-29T10:00:00+02:00', '2029-02-28T10:00:00+01:00'],
]);

it('tarif Parťák: 100 minut, tři cenové body pilotu a strop doplatku 200 Kč', function () {
    $plan = new AssistantPlan;

    expect($plan->includedMinutes())->toBe(100)
        ->and($plan->pricePoints())->toBe([39_000, 69_000, 99_000])
        ->and($plan->defaultOverageCap())->toBe(20_000);
});

it('los vybírá jen z cenových bodů tarifu a dojde na každý', function () {
    $draws = array_map(fn () => (new RandomPricePointDraw)->draw(new AssistantPlan), range(1, 300));

    expect(array_values(array_unique($draws)))->toEqualCanonicalizing([39_000, 69_000, 99_000]);
});
