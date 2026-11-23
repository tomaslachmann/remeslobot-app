<?php

use App\Domain\Company\Company;
use App\Domain\CustomerPortal\PortalLink;
use App\Domain\CustomerPortal\PortalLinks;
use App\Domain\CustomerPortal\Quotes\Steps\Accept\AcceptanceCode;
use App\Domain\CustomerPortal\Steps\PortalStepInput;
use App\Domain\Jobs\Actions\AddJobContact;
use App\Domain\People\Actions\SetContactRefusal;
use App\Domain\Quotes\Actions\EditQuote;
use App\Domain\Quotes\Actions\SendQuote;
use App\Domain\Quotes\Content\QuoteContent;
use App\Domain\Quotes\Content\QuoteLine;
use App\Domain\Quotes\Quote;
use App\Domain\Quotes\QuoteRevision;
use App\Domain\Sms\Drivers\Fake\FakeSmsSender;
use App\Domain\Sms\SmsDailyCap;
use App\Domain\Units\Unit;
use App\Domain\Users\Methods\Phone\PhoneCodes;
use App\Domain\Users\SignIn\SignInOrigin;
use App\Domain\Users\SignIn\SignInRejected;
use App\Support\Database\Transaction;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Carbon\CarbonImmutable;
use Illuminate\Cache\RateLimiter as Limiter;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\People;
use Tests\Support\Quotes;
use Tests\Support\Rules;

/*
 * Jednorázový kód před „Přijímám“ (#274 část E, ADR 0005): jde jen SMS na číslo příjemce odkazu, uložený je jen
 * otisk vázaný na odkaz, verzi a klíč formuláře; 6 číslic, 10 minut, 5 pokusů, nový po 60 s, nejvýš 5 za hodinu
 * na odkaz. Průchod stránkou (vyžádání, pole kódu, přijetí, dvojí odeslání) testuje `PortalQuoteTest`.
 */

beforeEach(fn () => $this->travelTo(CarbonImmutable::parse('2026-11-20 10:00', 'Europe/Prague')));

/**
 * Odkaz zákazníka (nebo kontaktní osoby) k odeslané nabídce a ID její verze.
 *
 * @return array{PortalLink, string, string, string} odkaz, verze, ID zakázky, token
 */
function acceptanceCodeScene(string $companyName = 'Hájek podlahy', ?string $contactPhone = null): array
{
    $company = Companies::create($companyName);
    $id = Quotes::create($company);
    expect(Quotes::run($company, new SendQuote($id, 1))->ok())->toBeTrue();
    $job = Quotes::load($company, $id)->job_id;
    $person = Jobs::load($company, $job)->customer_person_id;
    if ($contactPhone !== null) {
        $person = People::create($company, 'Petr Výbor', $contactPhone);
        Jobs::run($company, new AddJobContact($job, $person));
    }
    $token = app(PortalLinks::class)->issue(Rules::tradesman($company), $job, $person);

    return [app(PortalLinks::class)->open($token) ?? throw new LogicException('Odkaz neplatí.'), Quotes::revision($company, $id)->id, $job, $token];
}

/**
 * Stav kódu a limity v cache `$store`: testy běží nad `array`, produkce nad `database` (atomické `add` a `increment`
 * v transakci se zámkem řádku; chybějící čítač tam `increment` nevytvoří).
 */
function acceptanceCodeStore(string $store): void
{
    config(['cache.default' => $store]);
    app()->forgetInstance(Limiter::class);
    RateLimiter::clearResolvedInstance(Limiter::class);
}

/** Další odkaz téhož příjemce k téže zakázce. */
function acceptanceCodeSecondLink(PortalLink $link): PortalLink
{
    $token = app(PortalLinks::class)->issue(Rules::tradesman(Companies::find($link->company_id)), $link->job_id, $link->person_id);

    return app(PortalLinks::class)->open($token) ?? throw new LogicException('Odkaz neplatí.');
}

/** Vyžádá kód (klíč formuláře `$requestKey`) a vrátí vstup přijetí s kódem z poslední SMS, nebo kód odmítnutí. */
function acceptanceCodeIssue(PortalLink $link, string $revision, ?string $requestKey = null, string $phone = '+420777123456'): PortalStepInput|string
{
    $code = app(AcceptanceCode::class);
    $refusal = $code->issue($link, $revision, PortalStepInput::actionKey($requestKey ?? (string) Str::uuid7()));
    if ($refusal !== null) {
        return $refusal;
    }
    preg_match('/\b(\d{6})\b/', app(FakeSmsSender::class)->lastTo($phone) ?? '', $match);
    $key = $code->pendingKey($link, $revision) ?? throw new LogicException('Kód nečeká.');

    return new PortalStepInput($revision, PortalStepInput::actionKey($key), 0, null, null, $match[1] ?? throw new LogicException('Kód nepřišel.'));
}

function acceptanceCodeWith(PortalStepInput $input, string $code): PortalStepInput
{
    return new PortalStepInput($input->subject, $input->key, 0, null, null, $code);
}

function acceptanceCodeWrong(PortalStepInput $input): PortalStepInput
{
    return acceptanceCodeWith($input, str_pad((string) (((int) $input->code + 1) % 1000000), 6, '0', STR_PAD_LEFT));
}

it('kód jde jen SMS na číslo příjemce odkazu: v cache je jen otisk, do událostí, místnosti ani na stránku nepatří', function () {
    [$link, $revision] = acceptanceCodeScene(contactPhone: '+420777000222');

    $input = acceptanceCodeIssue($link, $revision, phone: '+420777000222');

    $sent = app(FakeSmsSender::class)->sent();
    $stored = json_encode([Cache::get("portal-acceptance-code:{$link->company_id}:{$link->id}")]);
    $owner = DB::connection(Connections::OWNER);
    expect($sent)->toHaveCount(1)
        ->and($sent[0]['phone'])->toBe('+420777000222')
        ->and($sent[0]['text'])->toBe("Hájek podlahy: kód pro přijetí nabídky je {$input->code}. Platí 10 minut.")
        ->and($stored)->not->toContain($input->code)
        ->and(json_encode($owner->table('domain_events')->get()))->not->toContain($input->code)
        ->and($owner->table('room_messages')->count())->toBe(0);
});

it('kód má 6 číslic a pro každý text odmítnutí je text pro zákazníka', function () {
    [$link, $revision] = acceptanceCodeScene();

    expect(acceptanceCodeIssue($link, $revision)->code)->toMatch('/^\d{6}$/');
    foreach ([AcceptanceCode::MISSING, AcceptanceCode::WRONG, AcceptanceCode::EXPIRED, AcceptanceCode::EXHAUSTED, AcceptanceCode::TOO_SOON, AcceptanceCode::LIMIT, AcceptanceCode::PHONE_LIMIT, AcceptanceCode::UNAVAILABLE] as $refusal) {
        expect(Lang::has("portal.rejection.{$refusal}"))->toBeTrue($refusal);
    }
});

it('po pěti pokusech kód neplatí ani správný; pátý pokus ještě projde, je-li správný', function (int $wrong, ?string $expected, string $store) {
    acceptanceCodeStore($store);
    [$link, $revision] = acceptanceCodeScene();
    $input = acceptanceCodeIssue($link, $revision);
    $code = app(AcceptanceCode::class);

    for ($i = 1; $i <= $wrong; $i++) {
        expect($code->proven($link, acceptanceCodeWrong($input)))->toBe($i < 5 ? AcceptanceCode::WRONG : AcceptanceCode::EXHAUSTED);
    }

    // Stránka pole kódu ukáže, jen dokud zbývá pokus.
    expect($code->pendingKey($link, $revision) !== null)->toBe($expected === null)
        ->and($code->proven($link, $input))->toBe($expected);
})->with([
    'čtyři špatné' => [4, null],
    'pět špatných' => [5, AcceptanceCode::EXHAUSTED],
])->with(['array', 'database']);

it('chybějící čítač pokusů (vyprázdněná cache) kód nepustí ani správný', function (string $store) {
    acceptanceCodeStore($store);
    [$link, $revision] = acceptanceCodeScene();
    $input = acceptanceCodeIssue($link, $revision);
    $key = app(AcceptanceCode::class)->pendingKey($link, $revision);
    Cache::forget("portal-acceptance-code:{$link->company_id}:{$link->id}:attempts:{$key}");

    expect(app(AcceptanceCode::class)->proven($link, $input))->toBe(AcceptanceCode::EXHAUSTED);
})->with(['array', 'database']);

it('kód platí 10 minut, potom je prošlý a stránka ho nečeká', function (int $seconds, ?string $expected, string $store) {
    acceptanceCodeStore($store);
    [$link, $revision] = acceptanceCodeScene();
    $input = acceptanceCodeIssue($link, $revision);
    $this->travel($seconds)->seconds();

    expect(app(AcceptanceCode::class)->proven($link, $input))->toBe($expected);
})->with([
    'po 9:59' => [599, null],
    'po 10 minutách' => [600, AcceptanceCode::EXPIRED],
])->with(['array', 'database']);

it('dvojí odeslání vyžádání pošle jednu SMS; nový kód nejdřív po 60 s a starý formulář pak neplatí', function (string $store) {
    acceptanceCodeStore($store);
    [$link, $revision] = acceptanceCodeScene();
    $request = (string) Str::uuid7();
    $first = acceptanceCodeIssue($link, $revision, $request);
    $code = app(AcceptanceCode::class);

    expect(acceptanceCodeIssue($link, $revision, $request))->toEqual($first)
        ->and(acceptanceCodeIssue($link, $revision))->toBe(AcceptanceCode::TOO_SOON)
        ->and(app(FakeSmsSender::class)->sent())->toHaveCount(1);
    $this->travel(60)->seconds();
    $second = acceptanceCodeIssue($link, $revision);

    expect(app(FakeSmsSender::class)->sent())->toHaveCount(2)
        ->and($code->proven($link, $first))->toBe(AcceptanceCode::MISSING)
        ->and($code->proven($link, $second))->toBeNull();
})->with(['array', 'database']);

it('na odkaz odejde nejvýš 5 kódů za hodinu; odmítnutí „moc brzy“ se do nich nepočítá', function () {
    [$link, $revision] = acceptanceCodeScene();
    for ($i = 0; $i < 5; $i++) {
        expect(acceptanceCodeIssue($link, $revision))->toBeInstanceOf(PortalStepInput::class);
        if ($i === 0) {
            expect([acceptanceCodeIssue($link, $revision), acceptanceCodeIssue($link, $revision), acceptanceCodeIssue($link, $revision)])->toBe(array_fill(0, 3, AcceptanceCode::TOO_SOON));
        }
        $this->travel(61)->seconds();
    }

    expect(acceptanceCodeIssue($link, $revision))->toBe(AcceptanceCode::LIMIT);
    $this->travel(1)->hours();
    expect(acceptanceCodeIssue($link, $revision))->toBeInstanceOf(PortalStepInput::class)
        ->and(app(FakeSmsSender::class)->sent())->toHaveCount(6);
});

it('kód je vázaný na odkaz, verzi nabídky a klíč formuláře, i mezi firmami', function (Closure $other) {
    [$link, $revision, $job] = acceptanceCodeScene();
    $input = acceptanceCodeIssue($link, $revision);
    [$otherLink, $otherInput] = $other($link, $input, $job);

    expect(app(AcceptanceCode::class)->proven($otherLink, $otherInput))->toBe(AcceptanceCode::MISSING)
        ->and(app(AcceptanceCode::class)->proven($link, $input))->toBeNull();
})->with([
    'jiná verze' => [fn (PortalLink $link, PortalStepInput $input) => [$link, new PortalStepInput((string) Str::uuid7(), $input->key, 0, null, null, $input->code)]],
    'jiný formulář' => [fn (PortalLink $link, PortalStepInput $input) => [$link, new PortalStepInput($input->subject, PortalStepInput::actionKey((string) Str::uuid7()), 0, null, null, $input->code)]],
    'jiný příjemce téže zakázky' => [function (PortalLink $link, PortalStepInput $input, string $job) {
        $company = Companies::find($link->company_id);
        $contact = People::create($company, 'Petr Výbor', '+420777000222');
        Jobs::run($company, new AddJobContact($job, $contact));
        $token = app(PortalLinks::class)->issue(Rules::tradesman($company), $job, $contact);

        return [app(PortalLinks::class)->open($token), $input];
    }],
    'odkaz jiné firmy' => [fn (PortalLink $link, PortalStepInput $input) => [acceptanceCodeScene('Novák malby')[0], $input]],
]);

it('kód odejde i v noci a i zákazníkovi, který Báře zakázal psát: vyžádal si ho sám', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-20 23:30', 'Europe/Prague'));
    [$link, $revision] = acceptanceCodeScene();
    expect(CompanyActions::run(Companies::find($link->company_id), new SetContactRefusal($link->person_id, true))->ok())->toBeTrue();

    expect(acceptanceCodeIssue($link, $revision))->toBeInstanceOf(PortalStepInput::class)
        ->and(app(FakeSmsSender::class)->sent())->toHaveCount(1);
});

it('na číslo příjemce odejde nejvýš 10 kódů za 24 hodin přes všechny jeho odkazy', function () {
    [$link, $revision] = acceptanceCodeScene();
    $second = acceptanceCodeSecondLink($link);
    for ($i = 0; $i < 5; $i++) {
        expect(acceptanceCodeIssue($link, $revision))->toBeInstanceOf(PortalStepInput::class)
            ->and(acceptanceCodeIssue($second, $revision))->toBeInstanceOf(PortalStepInput::class);
        $this->travel(61)->seconds();
    }
    $this->travel(1)->hours();

    expect(acceptanceCodeIssue($link, $revision))->toBe(AcceptanceCode::PHONE_LIMIT)
        ->and(acceptanceCodeIssue($second, $revision))->toBe(AcceptanceCode::PHONE_LIMIT)
        ->and(app(FakeSmsSender::class)->sent())->toHaveCount(10);
    $this->travel(1)->days();
    expect(acceptanceCodeIssue($link, $revision))->toBeInstanceOf(PortalStepInput::class);
});

it('kód k přijetí se počítá do globálního denního stropu SMS s kódem, který sdílí s přihlášením', function () {
    config(['sign_in.limits.codes_per_day' => 2]);
    Log::spy();
    [$link, $revision] = acceptanceCodeScene();
    app(PhoneCodes::class)->send('+420777999888', new SignInOrigin('10.0.0.1'));
    expect(acceptanceCodeIssue($link, $revision))->toBeInstanceOf(PortalStepInput::class);
    $this->travel(61)->seconds();

    expect(acceptanceCodeIssue($link, $revision))->toBe(AcceptanceCode::UNAVAILABLE)
        ->and(app(FakeSmsSender::class)->sent())->toHaveCount(2);
    // Odmítnutí strop nezapočítá ani nezablokuje odstup: další den kód odejde hned.
    $this->travel(1)->days();
    expect(acceptanceCodeIssue($link, $revision))->toBeInstanceOf(PortalStepInput::class);
    Log::shouldHaveReceived('critical')->once();
});

it('přihlášení nad database store: strop počítá jen kód, který odešel, a provozovatele upozorní jednou za den', function () {
    acceptanceCodeStore('database');
    config(['sign_in.limits.codes_per_day' => 2]);
    Log::spy();
    $send = function (string $phone): ?string {
        try {
            app(PhoneCodes::class)->send($phone, new SignInOrigin('10.0.0.1'));

            return null;
        } catch (SignInRejected $rejected) {
            return $rejected->reasonCode;
        }
    };
    // Zápočet v transakci, která se vrátí, strop nespotřebuje.
    expect(fn () => Transaction::run(function () {
        SmsDailyCap::take();

        throw new RuntimeException('rollback');
    }))->toThrow(RuntimeException::class);

    expect([$send('+420777999881'), $send('+420777999882'), $send('+420777999883'), $send('+420777999884')])
        ->toBe([null, null, 'rate_limited', 'rate_limited'])
        ->and(app(FakeSmsSender::class)->sent())->toHaveCount(2)
        ->and(DB::table('sign_in_codes')->whereNotNull('code_hash')->count())->toBe(2);
    Log::shouldHaveReceived('critical')->once();
});

it('dokud ovladač SMS nedoručuje (fake mimo local a testing), „Přijímám“ se nenabídne', function () {
    [$link, , , $token] = acceptanceCodeScene();
    app()->detectEnvironment(fn () => 'production');

    expect(app(AcceptanceCode::class)->offered($link))->toBeFalse();
    $this->get("/p/{$token}")->assertOk()->assertDontSee('value="request_code"', false)->assertSee('value="ask"', false);
});

it('kód neodejde k verzi, kterou nejde přijmout: starší verze, přijatá nabídka, cena bez pravdivé věty o dani', function (Closure $change, string $refusal) {
    [$link, $revision, , $token] = acceptanceCodeScene();
    $company = Companies::find($link->company_id);
    $id = CompanyContext::run($company->id, fn () => QuoteRevision::query()->findOrFail($revision)->quote_id);
    $subject = $change($company, $id) ?? $revision;

    $this->post("/p/{$token}", ['step' => 'request_code', 'subject' => $subject, 'key' => (string) Str::uuid7()])
        ->assertStatus(422)->assertSee(__("portal.rejection.{$refusal}"));
    expect(app(FakeSmsSender::class)->sent())->toBe([]);
})->with([
    'odešla novější verze' => [function (Company $company, string $id) {
        expect(Quotes::run($company, new EditQuote($id, 2, Quotes::content('Jen obývák')))->ok())->toBeTrue()
            ->and(Quotes::run($company, new SendQuote($id, 3))->ok())->toBeTrue();
    }, 'quote_changed'],
    'přijatá' => [fn (Company $company, string $id) => Quotes::setState($company, $id, Quote::ACCEPTED), 'quote_not_awaiting_acceptance'],
    'daň zčásti v částce a zčásti ji odvede zákazník' => [function (Company $company, string $id) {
        expect(Quotes::run($company, new EditQuote($id, 2, new QuoteContent([
            new QuoteLine('Materiál', '1.000', Unit::Piece, 100000, 'standard', 'standard', 'said'),
            new QuoteLine('Pokládka vinylu', '20.000', Unit::SquareMetre, 35000, 'reverse_charge_92e', null, 'said'),
        ], 'net', '2026-11-05', '2026-12-05')))->ok())->toBeTrue()
            ->and(Quotes::run($company, new SendQuote($id, 3))->ok())->toBeTrue();

        return Quotes::revision($company, $id)->id;
    }, 'quote_not_awaiting_acceptance'],
]);

it('kód s mezerami okolo projde: okraje ořízne globální TrimStrings', function () {
    [$link, $revision, , $token] = acceptanceCodeScene();
    $input = acceptanceCodeIssue($link, $revision);
    $key = app(AcceptanceCode::class)->pendingKey($link, $revision);

    $this->post("/p/{$token}", ['step' => 'accept', 'subject' => $revision, 'key' => $key, 'code' => " {$input->code} "])->assertStatus(303);
});

it('přijetí jiným formulářem čekající kód nespotřebuje', function () {
    [$link, $revision] = acceptanceCodeScene();
    $input = acceptanceCodeIssue($link, $revision);
    $code = app(AcceptanceCode::class);

    $code->used($link, new PortalStepInput($revision, PortalStepInput::actionKey((string) Str::uuid7()), 0, null, null, $input->code));

    expect($code->pendingKey($link, $revision))->not->toBeNull()->and($code->proven($link, $input))->toBeNull();
});
