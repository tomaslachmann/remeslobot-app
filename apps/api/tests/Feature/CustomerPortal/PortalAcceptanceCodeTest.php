<?php

use App\Domain\CustomerPortal\PortalLink;
use App\Domain\CustomerPortal\PortalLinks;
use App\Domain\CustomerPortal\Quotes\Steps\Accept\AcceptanceCode;
use App\Domain\CustomerPortal\Steps\PortalStepInput;
use App\Domain\Jobs\Actions\AddJobContact;
use App\Domain\People\Actions\SetContactRefusal;
use App\Domain\Quotes\Actions\SendQuote;
use App\Domain\Sms\Drivers\Fake\FakeSmsSender;
use App\Support\Tenancy\Connections;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;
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
 * @return array{PortalLink, string, string} odkaz, verze, ID zakázky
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

    return [app(PortalLinks::class)->open($token) ?? throw new LogicException('Odkaz neplatí.'), Quotes::revision($company, $id)->id, $job];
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
    foreach ([AcceptanceCode::MISSING, AcceptanceCode::WRONG, AcceptanceCode::EXPIRED, AcceptanceCode::EXHAUSTED, AcceptanceCode::TOO_SOON, AcceptanceCode::LIMIT] as $refusal) {
        expect(Lang::has("portal.rejection.{$refusal}"))->toBeTrue($refusal);
    }
});

it('po pěti pokusech kód neplatí ani správný; pátý pokus ještě projde, je-li správný', function (int $wrong, ?string $expected) {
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
]);

it('kód platí 10 minut, potom je prošlý a stránka ho nečeká', function (int $seconds, ?string $expected) {
    [$link, $revision] = acceptanceCodeScene();
    $input = acceptanceCodeIssue($link, $revision);
    $this->travel($seconds)->seconds();

    expect(app(AcceptanceCode::class)->proven($link, $input))->toBe($expected);
})->with([
    'po 9:59' => [599, null],
    'po 10 minutách' => [600, AcceptanceCode::EXPIRED],
]);

it('dvojí odeslání vyžádání pošle jednu SMS; nový kód nejdřív po 60 s a starý formulář pak neplatí', function () {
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
});

it('na odkaz odejde nejvýš 5 kódů za hodinu', function () {
    [$link, $revision] = acceptanceCodeScene();
    for ($i = 0; $i < 5; $i++) {
        expect(acceptanceCodeIssue($link, $revision))->toBeInstanceOf(PortalStepInput::class);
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
