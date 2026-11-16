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
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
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
    fakeUsdSource(usdRate('2026-11-16', 22999));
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
    expect($conversion->hellers(1_000_000, LocalDate::fromString('2026-11-13')))->toBe(2205)
        ->and($conversion->hellers(1_000_000, LocalDate::fromString('2026-11-16')))->toBe(2218)
        // víkend a pondělí před vyhlášením: páteční kurz
        ->and($conversion->hellers(1_000_000, LocalDate::fromString('2026-11-15')))->toBe(2205)
        // budoucí den bez lístku: poslední známý
        ->and($conversion->hellers(1_000_000, LocalDate::fromString('2026-11-20')))->toBe(2218);
});

it('bez jakéhokoli kurzu do dne útraty převod selže a provozovatel dostane alarm', function () {
    app(UsdRates::class)->store(usdRate('2026-11-16', 22182));
    Log::spy();

    expect(fn () => app(SpendConversion::class)->hellers(500_000, LocalDate::fromString('2026-11-13')))
        ->toThrow(ExchangeRateMissing::class);

    Log::shouldHaveReceived('critical')->once()->withArgs(fn (string $message, array $context) => str_contains($message, 'Chybí kurz USD')
        && str_contains($message, 'ai:fetch-usd-rate --day=2026-11-13')
        && $context === ['day' => '2026-11-13']);
});

it('alarm bez kurzu odejde pro týž den nejvýš jednou za hodinu, pro jiný den znovu', function () {
    Log::spy();
    $conversion = app(SpendConversion::class);

    foreach (['2026-11-13', '2026-11-13', '2026-11-12'] as $day) {
        expect(fn () => $conversion->hellers(1, LocalDate::fromString($day)))->toThrow(ExchangeRateMissing::class);
    }
    $this->travel(59)->minutes();
    expect(fn () => $conversion->hellers(1, LocalDate::fromString('2026-11-13')))->toThrow(ExchangeRateMissing::class);
    Log::shouldHaveReceived('critical')->twice()->withArgs(fn (string $message) => str_contains($message, 'Chybí kurz USD'));

    $this->travel(2)->minutes();
    expect(fn () => $conversion->hellers(1, LocalDate::fromString('2026-11-13')))->toThrow(ExchangeRateMissing::class);
    Log::shouldHaveReceived('critical')->times(3)->withArgs(fn (string $message) => str_contains($message, 'Chybí kurz USD'));
});

it('když se kurz nestáhne, provozovatel dostane alarm, nic se neuloží a převod bere poslední známý', function () {
    CarbonImmutable::setTestNow('2026-11-17 14:45', FetchUsdRateCommand::TIMEZONE);
    app(UsdRates::class)->store(usdRate('2026-11-16', 22182));
    fakeUsdSource(null);
    Log::spy();

    $this->artisan('ai:fetch-usd-rate')->assertFailed();

    expect(storedUsdRates())->toHaveCount(1)
        ->and(app(SpendConversion::class)->hellers(1_000_000, LocalDate::fromString('2026-11-17')))->toBe(2218);
    Log::shouldHaveReceived('critical')->once()->withArgs(fn (string $message, array $context) => str_contains($message, 'nestáhl')
        && str_contains($message, '--day=2026-11-17')
        && $context === ['day' => '2026-11-17', 'failure' => RuntimeException::class]);
});

/*
 * Tabulka převodu ke schválení zakladatelem (definice hotovo, peníze): útrata v µUSD, kurz z lístku
 * (tisíciny Kč za `množství` USD) → haléře, celý haléř polovinou nahoru přes `ExactAmount::mulDiv`.
 */
it('převod útraty na haléře podle tabulky', function (int $microUsd, int $millicrowns, int $amount, int $hellers) {
    expect(usdRate('2026-11-16', $millicrowns, $amount)->hellers($microUsd))->toBe($hellers);
})->with([
    'nulová útrata' => [0, 22_182, 1, 0],
    '1 USD při 22,182 Kč' => [1_000_000, 22_182, 1, 2_218],
    '1 USD při 22,185 Kč: 2 218,5 haléře nahoru' => [1_000_000, 22_185, 1, 2_219],
    '1 USD při 22,184 Kč: 2 218,4 haléře dolů' => [1_000_000, 22_184, 1, 2_218],
    '1 µUSD: zlomek haléře na nulu' => [1, 22_182, 1, 0],
    'přesně půl haléře nahoru: 250 µUSD při 20 Kč' => [250, 20_000, 1, 1],
    'těsně pod půl haléře dolů: 249 µUSD při 20 Kč' => [249, 20_000, 1, 0],
    '100 USD na lístku za 2 218,2 Kč' => [1_000_000, 2_218_200, 100, 2_218],
    'kolem měkkého stropu: 4,5 USD při 22,222 Kč = 9 999,9 haléře' => [4_500_000, 22_222, 1, 10_000],
    'kolem tvrdého stropu: 13,5 USD při 22,222 Kč = 29 999,7 haléře' => [13_500_000, 22_222, 1, 30_000],
    'velká útrata 1 000 000 USD bez přetečení' => [1_000_000_000_000, 22_182, 1, 2_218_200_000],
]);

it('přetečení haléřů skončí chybou dat, ne odmítnutím uživateli', function () {
    expect(fn () => usdRate('2026-11-16', 20_000_000)->hellers(PHP_INT_MAX))->toThrow(OverflowException::class);
});

it('převod odmítne zápornou útratu a lístek s nulovým kurzem nebo množstvím', function () {
    expect(fn () => usdRate('2026-11-16', 22_182)->hellers(-1))->toThrow(InvalidArgumentException::class)
        ->and(fn () => usdRate('2026-11-16', 0))->toThrow(InvalidArgumentException::class)
        ->and(fn () => usdRate('2026-11-16', 22_182, 0))->toThrow(InvalidArgumentException::class);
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

it('úloha je naplánovaná po vyhlášení lístku a ještě jednou později, v pražském čase', function () {
    $events = array_values(array_filter(app(Schedule::class)->events(), fn (Event $event) => str_contains((string) $event->command, 'ai:fetch-usd-rate')));

    expect(array_map(fn (Event $event) => [$event->expression, $event->timezone], $events))
        ->toBe([['45 14 * * *', 'Europe/Prague'], ['30 16 * * *', 'Europe/Prague']]);
});

it('aplikace kurzy jen čte a připisuje, měnit ani mazat je nesmí', function () {
    expect(TablePrivileges::for(Roles::APP, 'usd_exchange_rates'))->toContain('select', 'insert')
        ->not->toContain('update', 'delete', 'truncate');
});

it('kurz mimo pásmo věrohodnosti nebo s nečekaným dnem se neuloží a jde do alarmu', function (UsdRate $published) {
    CarbonImmutable::setTestNow('2026-11-16 14:45', FetchUsdRateCommand::TIMEZONE);
    fakeUsdSource($published);
    Log::spy();

    $this->artisan('ai:fetch-usd-rate')->assertFailed();

    expect(storedUsdRates())->toBe([]);
    Log::shouldHaveReceived('critical')->once()->withArgs(fn (string $message, array $context) => str_contains($message, 'nestáhl')
        && $context === ['day' => '2026-11-16', 'failure' => UnexpectedValueException::class]);
})->with([
    'kurz za 100 USD s množstvím 1' => fn () => usdRate('2026-11-16', 2_218_200),
    'kurz o řád menší' => fn () => usdRate('2026-11-16', 2_218),
    'den v budoucnu' => fn () => usdRate('2026-11-17', 22_182),
    'lístek starší než týden' => fn () => usdRate('2026-11-08', 22_182),
    'těsně nad horní hranicí' => fn () => usdRate('2026-11-16', 60_001),
    'těsně pod dolní hranicí' => fn () => usdRate('2026-11-16', 9_999),
    'kurz za 1 USD vydaný za 100 USD' => fn () => usdRate('2026-11-16', 22_182, 100),
]);

it('pásmo věrohodnosti a stáří lístku platí včetně hranic z konfigurace a počítají s množstvím', function (UsdRate $published) {
    CarbonImmutable::setTestNow('2026-11-16 14:45', FetchUsdRateCommand::TIMEZONE);
    fakeUsdSource($published);

    $this->artisan('ai:fetch-usd-rate')->assertSuccessful();

    expect(storedUsdRates())->toBe([['valid_on' => (string) $published->validOn, 'amount' => $published->amount, 'rate_millicrowns' => $published->rateMillicrowns]]);
})->with([
    'horní hranice 60 Kč za 100 USD' => fn () => usdRate('2026-11-16', 6_000_000, 100),
    'dolní hranice 10 Kč za 100 USD' => fn () => usdRate('2026-11-16', 1_000_000, 100),
    'lístek starý přesně 7 dní' => fn () => usdRate('2026-11-09', 22_182),
]);

it('lístek s dnem po dotazovaném dni nebo po dnešku se neuloží ani s --day', function (string $day, string $validOn) {
    CarbonImmutable::setTestNow('2026-11-16 14:45', FetchUsdRateCommand::TIMEZONE);
    fakeUsdSource(usdRate($validOn, 22_182));

    $this->artisan('ai:fetch-usd-rate', ['--day' => $day])->assertFailed();

    expect(storedUsdRates())->toBe([]);
})->with([
    'po dotazovaném dni' => ['2026-11-02', '2026-11-03'],
    'dotaz do budoucna, lístek po dnešku' => ['2026-11-20', '2026-11-17'],
]);

it('--day doplní starší den a neplatný den odmítne bez volání zdroje', function () {
    CarbonImmutable::setTestNow('2026-11-16 14:45', FetchUsdRateCommand::TIMEZONE);
    fakeUsdSource(usdRate('2026-11-02', 22_010));

    $this->artisan('ai:fetch-usd-rate', ['--day' => '2026-11-02'])->assertSuccessful();
    $this->artisan('ai:fetch-usd-rate', ['--day' => '2. 11.'])->assertFailed();

    expect(storedUsdRates())->toBe([['valid_on' => '2026-11-02', 'amount' => 1, 'rate_millicrowns' => 22_010]])
        ->and(app(UsdRateSource::class)->asked ?? null)->toBe(['2026-11-02']);
});

it('v pracovní den bez dnešního lístku úloha varuje, o víkendu ne', function (string $now, bool $warned) {
    CarbonImmutable::setTestNow($now, FetchUsdRateCommand::TIMEZONE);
    fakeUsdSource(usdRate('2026-11-13', 22_050));
    Log::spy();

    $this->artisan('ai:fetch-usd-rate')->assertSuccessful();

    if (! $warned) {
        Log::shouldNotHaveReceived('warning');

        return;
    }
    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context) => str_contains($message, 'zatím není')
        && $context === ['day' => '2026-11-16', 'published' => '2026-11-13']);
})->with([
    'pondělí' => ['2026-11-16 16:30', true],
    'sobota' => ['2026-11-14 16:30', false],
]);

it('když se stažený kurz nepodaří uložit, provozovatel dostane alarm', function () {
    CarbonImmutable::setTestNow('2026-11-16 14:45', FetchUsdRateCommand::TIMEZONE);
    // Množství přes rozsah sloupce `integer`: zápis selže v databázi.
    fakeUsdSource(usdRate('2026-11-16', 22_182 * 3_000_000_000, 3_000_000_000));
    Log::spy();

    $this->artisan('ai:fetch-usd-rate')->assertFailed();

    Log::shouldHaveReceived('critical')->once()->withArgs(fn (string $message, array $context) => str_contains($message, 'neuložil')
        && $context['failure'] === QueryException::class);
});

it('chyba ČNB skončí alarmem a prázdnou tabulkou, nic se neuloží', function (Closure $response) {
    CarbonImmutable::setTestNow('2026-11-16 14:45', FetchUsdRateCommand::TIMEZONE);
    Sleep::fake();
    Http::fake(['api.cnb.cz/*' => $response]);
    Log::spy();

    $this->artisan('ai:fetch-usd-rate')->assertFailed();

    expect(storedUsdRates())->toBe([]);
    Log::shouldHaveReceived('critical')->once()->withArgs(fn (string $message) => str_contains($message, 'nestáhl'));
})->with([
    '5xx' => fn () => fn () => Http::response('chyba', 503),
    'timeout' => fn () => fn () => Http::failedConnection('timeout'),
    'odpověď mimo JSON' => fn () => fn () => Http::response('<html>údržba</html>', 200),
    'USD s množstvím 0' => fn () => fn () => Http::response(['rates' => [['validFor' => '2026-11-16', 'amount' => 0, 'currencyCode' => 'USD', 'rate' => 22.182]]]),
    'USD s kurzem 0' => fn () => fn () => Http::response(['rates' => [['validFor' => '2026-11-16', 'amount' => 1, 'currencyCode' => 'USD', 'rate' => 0]]]),
]);
