<?php

use App\Domain\Ai\Internal\Spending\Rates\FetchUsdRateCommand;
use App\Domain\Ai\Internal\Spending\Rates\Sources\Cnb\CnbUsdRateSource;
use App\Domain\Ai\Internal\Spending\Rates\Sources\UsdRateSource;
use App\Domain\Ai\Internal\Spending\Rates\UsdRate;
use App\Domain\Ai\Internal\Spending\Rates\UsdRates;
use App\Domain\Ai\Spending\ExchangeRateMissing;
use App\Domain\Ai\Spending\SpendConversion;
use App\Support\Tenancy\Roles;
use App\Support\Time\LocalDate;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\Support\TablePrivileges;

/*
 * Denní kurz ČNB pro převod útraty na koruny (#1117, rozhodnutí zakladatele 16. 11. 2026: „Denní
 * kurz ČNB“). Zdroj kurzu je v testech fake; adaptér ČNB jde přes `Http::fake`, skutečné API se
 * nevolá.
 */

function usdRate(string $day, int $millicrowns, int $amount = 1): UsdRate
{
    return new UsdRate(LocalDate::fromString($day), $amount, $millicrowns);
}

/**
 * Fake zdroj: na každý den vrátí `$published`, nebo selže, jako když ČNB neodpoví.
 */
function fakeUsdSource(?UsdRate $published): void
{
    app()->instance(UsdRateSource::class, new class($published) implements UsdRateSource
    {
        /** @var list<string> */
        public array $asked = [];

        public function __construct(private ?UsdRate $published) {}

        public function published(LocalDate $day): UsdRate
        {
            $this->asked[] = (string) $day;

            return $this->published ?? throw new RuntimeException('ČNB neodpověděla');
        }
    });
}

/** @return list<array{valid_on: string, amount: int, rate_millicrowns: int}> */
function storedUsdRates(): array
{
    return array_map(fn (object $row) => (array) $row, DB::table('usd_exchange_rates')->orderBy('valid_on')->get(['valid_on', 'amount', 'rate_millicrowns'])->all());
}

afterEach(fn () => CarbonImmutable::setTestNow());

it('kurz se uloží jednou denně; opakované stažení téhož dne nic nezdvojí ani nepřepíše', function () {
    CarbonImmutable::setTestNow('2026-11-16 14:45', FetchUsdRateCommand::TIMEZONE);
    fakeUsdSource(usdRate('2026-11-16', 22182));

    $this->artisan('ai:fetch-usd-rate')->expectsOutputToContain('uložen')->assertSuccessful();
    fakeUsdSource(usdRate('2026-11-16', 99999));
    $this->artisan('ai:fetch-usd-rate')->expectsOutputToContain('už byl uložený')->assertSuccessful();

    expect(storedUsdRates())->toBe([['valid_on' => '2026-11-16', 'amount' => 1, 'rate_millicrowns' => 22182]]);
});

it('o víkendu ČNB vrátí páteční lístek a ten se uloží s pátečním dnem, ne jako sobota', function () {
    CarbonImmutable::setTestNow('2026-11-14 14:45', FetchUsdRateCommand::TIMEZONE);
    fakeUsdSource(usdRate('2026-11-13', 22050));
    $this->artisan('ai:fetch-usd-rate')->assertSuccessful();

    $source = app(UsdRateSource::class);
    expect(storedUsdRates())->toBe([['valid_on' => '2026-11-13', 'amount' => 1, 'rate_millicrowns' => 22050]])
        ->and($source->asked ?? null)->toBe(['2026-11-14']);
});

it('den lístku je pražský, i když v UTC je ještě předchozí den', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-16 23:30', 'UTC'));
    fakeUsdSource(usdRate('2026-11-17', 22100));

    $this->artisan('ai:fetch-usd-rate')->assertSuccessful();

    expect(app(UsdRateSource::class)->asked ?? null)->toBe(['2026-11-17']);
});

it('převod bere kurz dne útraty a chybějící den nahradí posledním známým před ním', function () {
    $rates = app(UsdRates::class);
    $rates->store(usdRate('2026-11-13', 22050));
    $rates->store(usdRate('2026-11-16', 22182));
    $conversion = app(SpendConversion::class);

    // 1 USD = 1 000 000 µUSD
    expect($conversion->halers(1_000_000, LocalDate::fromString('2026-11-13')))->toBe(2205)
        ->and($conversion->halers(1_000_000, LocalDate::fromString('2026-11-16')))->toBe(2218)
        // víkend a pondělí před vyhlášením: páteční kurz
        ->and($conversion->halers(1_000_000, LocalDate::fromString('2026-11-15')))->toBe(2205)
        // budoucí den bez lístku: poslední známý
        ->and($conversion->halers(1_000_000, LocalDate::fromString('2026-11-20')))->toBe(2218);
});

it('bez jakéhokoli kurzu do dne útraty převod selže a provozovatel dostane alarm', function () {
    app(UsdRates::class)->store(usdRate('2026-11-16', 22182));
    Log::spy();

    expect(fn () => app(SpendConversion::class)->halers(500_000, LocalDate::fromString('2026-11-13')))
        ->toThrow(ExchangeRateMissing::class);

    Log::shouldHaveReceived('critical')->once()->withArgs(fn (string $message, array $context) => str_contains($message, 'Chybí kurz USD')
        && $context === ['day' => '2026-11-13']);
});

it('když se kurz nestáhne, provozovatel dostane alarm, nic se neuloží a převod bere poslední známý', function () {
    CarbonImmutable::setTestNow('2026-11-17 14:45', FetchUsdRateCommand::TIMEZONE);
    app(UsdRates::class)->store(usdRate('2026-11-16', 22182));
    fakeUsdSource(null);
    Log::spy();

    $this->artisan('ai:fetch-usd-rate')->assertFailed();

    expect(storedUsdRates())->toHaveCount(1)
        ->and(app(SpendConversion::class)->halers(1_000_000, LocalDate::fromString('2026-11-17')))->toBe(2218);
    Log::shouldHaveReceived('critical')->once()->withArgs(fn (string $message, array $context) => str_contains($message, 'nestáhl')
        && $context === ['day' => '2026-11-17', 'failure' => RuntimeException::class]);
});

it('převod zaokrouhlí na celý haléř polovinou nahoru a počítá s množstvím na lístku', function () {
    // 0,5 haléře: 1 µUSD × 5 000 000 tisícin / 10⁷
    expect(usdRate('2026-11-16', 5_000_000)->halers(1))->toBe(1)
        ->and(usdRate('2026-11-16', 4_999_999)->halers(1))->toBe(0)
        ->and(usdRate('2026-11-16', 22182)->halers(0))->toBe(0)
        // 100 USD za 2 218,2 Kč: 1 USD = 22,182 Kč
        ->and(usdRate('2026-11-16', 2_218_200, 100)->halers(1_000_000))->toBe(2218)
        ->and(fn () => usdRate('2026-11-16', 0))->toThrow(InvalidArgumentException::class);
});

it('adaptér ČNB vezme z lístku kurz USD s jeho dnem platnosti', function () {
    Http::fake(['api.cnb.cz/*' => Http::response(['rates' => [
        ['validFor' => '2026-11-13', 'order' => 219, 'country' => 'Australia', 'currency' => 'dollar', 'amount' => 1, 'currencyCode' => 'AUD', 'rate' => 14.998],
        ['validFor' => '2026-11-13', 'order' => 219, 'country' => 'USA', 'currency' => 'dollar', 'amount' => 1, 'currencyCode' => 'USD', 'rate' => 22.05],
    ]])]);

    $rate = app(CnbUsdRateSource::class)->published(LocalDate::fromString('2026-11-15'));

    expect([(string) $rate->validOn, $rate->amount, $rate->rateMillicrowns])->toBe(['2026-11-13', 1, 22050]);
    Http::assertSent(fn (Request $request) => $request->url() === 'https://api.cnb.cz/cnbapi/exrates/daily?date=2026-11-15&lang=EN');
});

it('adaptér ČNB odmítne lístek bez kurzu USD i kurz v nečekaném tvaru', function (array $rates) {
    Http::fake(['api.cnb.cz/*' => Http::response(['rates' => $rates])]);

    expect(fn () => app(CnbUsdRateSource::class)->published(LocalDate::fromString('2026-11-16')))
        ->toThrow(UnexpectedValueException::class);
})->with([
    'bez USD' => [[['validFor' => '2026-11-16', 'amount' => 1, 'currencyCode' => 'EUR', 'rate' => 24.3]]],
    'kurz jako text' => [[['validFor' => '2026-11-16', 'amount' => 1, 'currencyCode' => 'USD', 'rate' => '22,182']]],
]);

it('úloha je naplánovaná jednou denně po vyhlášení lístku v pražském čase', function () {
    $events = array_values(array_filter(app(Schedule::class)->events(), fn (Event $event) => str_contains((string) $event->command, 'ai:fetch-usd-rate')));

    expect($events)->toHaveCount(1)
        ->and($events[0]->expression)->toBe('45 14 * * *')
        ->and($events[0]->timezone)->toBe('Europe/Prague');
});

it('aplikace kurzy jen čte a připisuje, měnit ani mazat je nesmí', function () {
    expect(TablePrivileges::for(Roles::APP, 'usd_exchange_rates'))->toContain('select', 'insert')
        ->not->toContain('update', 'delete', 'truncate');
});
