<?php

use App\Domain\Subscriptions\Periods\Year\YearlyBilling;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use Tests\Support\Akce\VlozRadek;
use Tests\Support\CompanyActions;
use Tests\Support\Firmy;
use Tests\Support\Subscriptions;

/*
 * Izolace firem u předplatného (#317, ADR 0038): firma B nevidí předplatné firmy A, příkaz
 * s jeho ID je 404 a databáze odmítne řádek s firmou mimo kontext.
 */

it('firma B nevidí předplatné firmy A a každá má svoje', function () {
    [$a, $b] = Firmy::dve();
    Subscriptions::start($a);

    expect(CompanyActions::count($a, 'subscriptions'))->toBe(1)
        ->and(CompanyActions::count($b, 'subscriptions'))->toBe(0);

    Subscriptions::start($b);

    expect(Subscriptions::of($a)->id)->not->toBe(Subscriptions::of($b)->id);
});

it('firma B nezmění předplatné firmy A: příkaz s jeho ID je 404', function () {
    [$a, $b] = Firmy::dve();
    $owner = Firmy::memberOfBoth($a, $b);
    $id = Subscriptions::start($a)->data['subscription_id'];
    Subscriptions::start($b);

    expect(fn () => Subscriptions::choose($b, $owner, $id, YearlyBilling::NAME, 1))->toThrow(ModelNotFoundException::class)
        ->and(Subscriptions::of($a)->billing_period)->toBe('month')
        ->and(Subscriptions::of($a)->version)->toBe(1);
});

it('ID, které není UUID, je taky 404', function () {
    [$a] = Firmy::dve();
    $owner = Firmy::user();
    Firmy::clen($a, $owner);
    Subscriptions::start($a);

    expect(fn () => Subscriptions::choose($a, $owner, 'neni-uuid', YearlyBilling::NAME, 1))->toThrow(ModelNotFoundException::class);
});

it('firma A nezapíše předplatné s company_id firmy B', function () {
    [$a, $b] = Firmy::dve();

    expect(fn () => CompanyActions::run($a, new VlozRadek('subscriptions', [
        'id' => (string) Str::uuid7(), 'company_id' => $b->id, 'plan' => 'assistant', 'price_point' => 39_000, 'currency' => 'CZK',
        'billing_period' => 'month', 'minutes_included' => 30, 'overage_cap' => 20_000, 'period_start' => now(), 'trial_ends_at' => now(),
    ])))->toThrow(QueryException::class);
});
