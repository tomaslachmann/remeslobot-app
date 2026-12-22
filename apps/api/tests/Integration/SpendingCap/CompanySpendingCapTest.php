<?php

use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueDropReason;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Modes\Watcher\Cues\CueStatus;
use App\Domain\Company\Actions\SwitchReducedMode;
use App\Domain\Company\Company;
use App\Domain\Company\ReducedMode\Reasons\HardCap\HardCapReason;
use App\Domain\Company\ReducedMode\Reasons\PaymentFailed\PaymentFailedReason;
use App\Domain\Company\ReducedMode\Reasons\TrialEnd\TrialEndReason;
use App\Domain\SpendingCap\Cap\SpendingCap;
use App\Domain\SpendingCap\Cap\SpendingCapState;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\CompanySpends;
use Tests\Support\Subscriptions;

/*
 * Stav stropu útraty firmy nad skutečným portem `SpendingCap` (#1118, návrh §1.6): měkký 100 Kč,
 * tvrdý 300 Kč za kalendářní měsíc v pásmu firmy, útrata po dnech převedená denním kurzem ČNB
 * (#1117). Strop platí od své částky včetně. Kurz 20 Kč/USD: 1 USD = 1 000 000 mikro-USD = 2 000 haléřů.
 */

uses(CleanDatabase::class);

/** Kurz 20 Kč/USD vyjádřený v mikro-USD na korunu: 50 000 mikro-USD = 1 Kč. */
const MICRO_USD_PER_CROWN = 50_000;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-20 10:00', 'Europe/Prague'));
    $this->company = Companies::create('Hájek podlahy');
    capRate('2026-10-01', 20_000);
});

function capRate(string $day, int $millicrowns): void
{
    DB::connection(Connections::OWNER)->table('usd_exchange_rates')->insert(['valid_on' => $day, 'amount' => 1, 'rate_millicrowns' => $millicrowns]);
}

function spent(Company $company, string $day, int $microUsd, string $mode = 'customer'): void
{
    CompanySpends::table()->insert([
        'company_id' => $company->id, 'local_date' => $day, 'mode' => $mode,
        'cost_microusd' => $microUsd, 'estimated_calls' => 0, 'unknown_usage_calls' => 0,
    ]);
}

function capState(Company $company): SpendingCapState
{
    return CompanyContext::run($company->id, fn () => app(SpendingCap::class)->state($company->id));
}

it('stav stropu podle útraty za měsíc', function (int $crownsMicroUsd, SpendingCapState $state) {
    spent($this->company, '2026-11-20', $crownsMicroUsd);

    expect(capState($this->company))->toBe($state);
})->with([
    'bez útraty' => [0, SpendingCapState::Below],
    '99,99 Kč' => [100 * MICRO_USD_PER_CROWN - 500, SpendingCapState::Below],
    'přesně 100 Kč' => [100 * MICRO_USD_PER_CROWN, SpendingCapState::Soft],
    '299,99 Kč' => [300 * MICRO_USD_PER_CROWN - 500, SpendingCapState::Soft],
    'přesně 300 Kč' => [300 * MICRO_USD_PER_CROWN, SpendingCapState::Hard],
    '1 000 Kč' => [1000 * MICRO_USD_PER_CROWN, SpendingCapState::Hard],
]);

it('sečte všechny režimy a dny měsíce, každý den převede jeho kurzem', function () {
    // 1. 11. platí kurz z října (20 Kč), od 10. 11. 25 Kč/USD.
    capRate('2026-11-10', 25_000);
    spent($this->company, '2026-11-01', 2_000_000, 'customer');                 // 40,00 Kč
    spent($this->company, '2026-11-01', 1_000_000, 'tradesman');                // 20,00 Kč
    spent($this->company, '2026-11-15', 1_000_000, 'customer');                 // 25,00 Kč
    spent($this->company, '2026-11-20', 599_996, 'watcher');                    // 14,9999 Kč → 15,00 Kč

    expect(capState($this->company))->toBe(SpendingCapState::Soft);

    DB::connection(Connections::OWNER)->table('company_spend_days')->where('local_date', '2026-11-20')->update(['cost_microusd' => 599_795]);

    // 14,994875 Kč → 14,99 Kč: celkem 99,99 Kč.
    expect(capState($this->company))->toBe(SpendingCapState::Below);
});

it('měsíc firmy je kalendářní měsíc v jejím pásmu; minulý měsíc se nepočítá', function () {
    DB::connection(Connections::OWNER)->table('companies')->where('id', $this->company->id)->update(['timezone' => 'Pacific/Auckland']);
    spent($this->company, '2026-11-30', 300 * MICRO_USD_PER_CROWN);

    // 30. 11. 10:59 UTC je v Aucklandu ještě listopad, v 11:00 UTC už 1. prosinec.
    $this->travelTo(CarbonImmutable::parse('2026-11-30 10:59Z'));
    expect(capState($this->company))->toBe(SpendingCapState::Hard);

    $this->travelTo(CarbonImmutable::parse('2026-11-30 11:00Z'));
    expect(capState($this->company))->toBe(SpendingCapState::Below);
});

it('dnešek bez lístku jde kurzem předchozího dne', function () {
    capRate('2026-11-19', 30_000);
    spent($this->company, '2026-11-20', 3_333_334);                         // 100,00002 Kč kurzem 19. 11.

    expect(capState($this->company))->toBe(SpendingCapState::Soft);
});

it('úsporný režim po tvrdém stropu je tvrdý strop i s nulovou útratou', function () {
    CompanyActions::run($this->company, SwitchReducedMode::enter(HardCapReason::NAME));

    expect(capState($this->company))->toBe(SpendingCapState::Hard);
});

it('úsporný režim z jiného důvodu nad tvrdým stropem tvrdý strop nevrací (#662)', function (string $reason) {
    spent($this->company, '2026-11-20', 1000 * MICRO_USD_PER_CROWN);
    Subscriptions::payments();
    CompanyActions::run($this->company, SwitchReducedMode::enter($reason));

    expect(capState($this->company))->toBe(SpendingCapState::Soft);
})->with([TrialEndReason::NAME, PaymentFailedReason::NAME]);

it('bez kurzu je firma nad měkkým stropem a provozovatel dostane alarm', function (int $microUsd) {
    DB::connection(Connections::OWNER)->table('usd_exchange_rates')->delete();
    spent($this->company, '2026-11-20', $microUsd);
    $alarms = CompanySpends::captureAlarms();

    expect(capState($this->company))->toBe(SpendingCapState::Soft)
        ->and(array_column((array) $alarms, 1))->toBe([['day' => '2026-11-20']]);
})->with([
    'útrata pod měkkým stropem' => [1],
    'útrata nad tvrdým stropem' => [1000 * MICRO_USD_PER_CROWN],
]);

it('den s nulovou útratou kurz nepotřebuje', function () {
    DB::connection(Connections::OWNER)->table('usd_exchange_rates')->delete();
    spent($this->company, '2026-11-20', 0);

    expect(capState($this->company))->toBe(SpendingCapState::Below);
});

function capCueFor(Company $company): AssistantCue
{
    $id = CompanyActions::run($company, new RecordCue('room', (string) Str::uuid7(), CueKind::Event, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), (string) $company->timezone->localDate(now())))->data['cue_id'];

    return CompanyContext::run($company->id, fn () => AssistantCue::query()->findOrFail($id));
}

it('stráže podnětů: tvrdý strop sloučí podnět do ranní porady, konec zkušebního období nad stropem ho zahodí', function () {
    spent($this->company, '2026-11-20', 1000 * MICRO_USD_PER_CROWN);
    $hard = capCueFor($this->company);
    Subscriptions::payments();
    CompanyActions::run($this->company, SwitchReducedMode::enter(TrialEndReason::NAME));
    $trialEnd = capCueFor($this->company);

    expect($hard->status)->toBe(CueStatus::Merged)
        ->and($trialEnd->status)->toBe(CueStatus::Dropped)
        ->and($trialEnd->drop_reason)->toBe(CueDropReason::ReducedMode);
});
