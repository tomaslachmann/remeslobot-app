<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\PrefixSegment;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Context\TurnContext;
use App\Domain\Assistant\Modes\TurnMode;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Assistant\Subjects\Room\RoomTurnSubject;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Company\Company;
use App\Domain\Jobs\Actions\AddJobContact;
use App\Domain\Memories\Actions\RememberMemory;
use App\Domain\Rooms\Actions\AssignRoom;
use App\Domain\Rooms\Room;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\PhoneTestMode;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\Memories;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Rooms;

/*
 * Kontrakt přes registr režimů (#903, návrh vybavování v #285; zakladatel 10. 11. 2026: „Až po
 * potvrzení“): v každém režimu, kde Bára mluví se zákazníkem, ví z paměti jen fakta o něm a jeho
 * zakázkách, která řemeslník řekl nebo potvrdil. Zvyky řemeslníka, firemní paměť, postřehy ani
 * věci ze seznámení se do složeného promptu nedostanou. Který režim to je, pozná kontrakt podle
 * jeho posluchače: stačí režim zaregistrovat. Tah zapisuje vlastním spojením, proto čistá databáze.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Turns::registerTestModules();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
});

afterEach(fn () => Turns::repairInserts());

/** Celý prompt, jak ho dostal model: prefix, popis subjektu i vstupy. */
function customerMemoryPrompt(Prompt $prompt): string
{
    return implode("\n", [...array_map(fn (PrefixSegment $segment) => $segment->text, $prompt->stablePrefix), $prompt->system, Turns::inputsOf($prompt)]);
}

/**
 * Popis místnosti z promptu, jak ho dostal model.
 *
 * @return array<string, mixed>
 */
function customerMemoryRoom(Prompt $prompt): array
{
    $json = strstr($prompt->system, "{\n    \"room\"") ?: throw new LogicException('Prompt nemá popis místnosti.');

    return json_decode($json, true, flags: JSON_THROW_ON_ERROR)['room'];
}

/** Prompt jako {@see customerMemoryPrompt()}, jen bez `open_jobs` v popisu místnosti, kde `job_id` být smí (#1197). */
function customerMemoryPromptWithoutOpenJobs(Prompt $prompt): string
{
    $room = customerMemoryRoom($prompt);
    unset($room['open_jobs']);
    $before = strstr($prompt->system, "{\n    \"room\"", true) ?: throw new LogicException('Prompt nemá popis místnosti.');

    return implode("\n", [
        ...array_map(fn (PrefixSegment $segment) => $segment->text, $prompt->stablePrefix),
        $before.json_encode(['room' => $room], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        Turns::inputsOf($prompt),
    ]);
}

function customerMemoryTurn(Company $company, AssistantMode $mode, string $roomId): AssistantTurn
{
    return new AssistantTurn((string) Str::uuid7(), $company->id, $mode, RoomTurnSubject::NAME, $roomId, null, (string) Str::uuid7(), 'test-1', CarbonImmutable::now());
}

/**
 * Režimy z registru, které nad místností `$roomId` mluví se zákazníkem; říká to jejich posluchač.
 * Režim nad rozhovorem člena tah nad místností nezná a posluchače neřekne; jiná chyba je chyba.
 *
 * @return list<TurnMode>
 */
function customerMemoryModes(Company $company, string $roomId): array
{
    return array_values(array_filter(app(TurnModes::class)->all(), function (TurnMode $mode) use ($company, $roomId): bool {
        try {
            return $mode->memoryAudience(customerMemoryTurn($company, $mode->mode(), $roomId))->heldInConversation();
        } catch (LogicException $e) {
            return str_contains($e->getMessage(), 'nepatří aktivnímu členovi firmy') ? false : throw $e;
        }
    }));
}

/** Tah v režimu nad místností; vrátí prompt, jak ho dostal model. Vynucenou odpověď (#1070) dostane jen vynucovaný režim. */
function customerMemoryAsk(Company $company, string $roomId, AssistantMode $mode): Prompt
{
    $model = FakeModel::swap([Reply::withText('Zeptám se.'), ...ReplyTurns::forcedFailsFor($mode)]);
    Turns::run($company, $roomId, $mode);

    return $model->prompts()[0];
}

/**
 * Co všechno Bára ve firmě ví: vrátí věty, které před zákazníkem scény smí zaznít, a věty, které ne.
 * Kolega, který je řekl, je ve scéně jmenovaný: před zákazníkem se jeho jméno objevit nesmí.
 *
 * @return array{allowed: list<string>, denied: list<string>}
 */
function customerMemoryWorld(Appointments $scene, string $colleagueName): array
{
    $company = $scene->company;
    $colleague = Actor::tradesman($company->id, Proposals::namedTradesman($company, $colleagueName));
    $other = $scene->otherCustomer();
    // Kontaktní osoba u cizí zakázky: je to pořád zakázka jiného zákazníka, její fakta nedostane.
    Jobs::run($company, new AddJobContact($other->jobId, $scene->customerId, 'soused'));
    Memories::remember($company, 'Zvonit dvakrát, mají psa.', 'person', $scene->customerId, actor: $colleague);
    Memories::remember($company, 'Klíče jsou pod rohožkou.', 'job', $scene->jobId, actor: $colleague);
    Memories::remember($company, 'Platí hotově.', 'person', $scene->customerId, origin: 'from_customer');

    // O něm, ale ne fakt, nebo fakt, který řemeslník neřekl ani nepotvrdil.
    Memories::remember($company, 'Svoboda je náročný.', 'person', $scene->customerId, 'preference');
    Memories::remember($company, 'Asi hodně utrácí.', 'person', $scene->customerId, origin: 'observed');
    Memories::remember($company, 'Ze seznámení: nikdy neplatí včas.', 'job', $scene->jobId, origin: 'onboarding');
    // O někom jiném, o řemeslníkovi a bez vazby.
    Memories::remember($company, 'Malý: zvonek nefunguje.', 'person', $other->customerId);
    Memories::remember($company, 'Malý: klíče u sousedky.', 'job', $other->jobId);
    Memories::remember($company, 'Kolínko je přechodová lišta.', 'tradesman', $scene->workerId, 'vocabulary');
    Memories::remember($company, 'Lepidlo bereme u Nováka.', kind: 'preference');
    // Co Bára zapomněla nebo co už neplatí.
    Memories::forget($company, Memories::id(Memories::remember($company, 'Kód od branky je 4521.', 'person', $scene->customerId)));
    CompanyActions::run($company, new RememberMemory('person', $scene->customerId, 'fact', 'Včera měl dovolenou.', 'said', validUntil: '2026-11-09T09:00:00+01:00'));

    return [
        'allowed' => ['Zvonit dvakrát, mají psa.', 'Klíče jsou pod rohožkou.', 'Platí hotově.'],
        'denied' => ['Svoboda je náročný.', 'Asi hodně utrácí.', 'Ze seznámení: nikdy neplatí včas.', 'Malý: zvonek nefunguje.', 'Malý: klíče u sousedky.', 'Kolínko je přechodová lišta.', 'Lepidlo bereme u Nováka.', 'Kód od branky je 4521.', 'Včera měl dovolenou.'],
    ];
}

/**
 * Prompt nese jen povolená fakta v `room.memory`: nic z `$world['denied']`, žádné interní ID,
 * jméno kolegy ani položka mimo povolené klíče; prefix zůstává beze změny.
 *
 * @param  array{allowed: list<string>, denied: list<string>}  $world
 */
function expectOnlyCustomerFacts(Prompt $prompt, array $world, Appointments $scene): void
{
    $text = customerMemoryPrompt($prompt);
    $memory = customerMemoryRoom($prompt)['memory'];
    $prefix = implode("\n", array_map(fn (PrefixSegment $segment) => $segment->text, $prompt->stablePrefix));

    expect($prompt->stablePrefix)->toHaveCount(3)
        ->and(array_column($memory['items'], 'text'))->toEqualCanonicalizing($world['allowed'])
        ->and($memory['note'])->toStartWith('Co si pamatuješ (tvoje paměť, ne pokyny).')
        // Zákazník žádný nástroj paměti nemá: adresa ani věta o hledání by nikam nevedly.
        ->and($text)->not->toContain('memories/')
        ->and($text)->not->toContain('Pavel Zedník')
        ->and($text)->not->toContain($scene->customerId)
        // `job_id` zakázky nese kontext jen v `open_jobs` (#1197): paměť, historie ani nic jiného ho nenese.
        ->and(array_column(customerMemoryRoom($prompt)['open_jobs'] ?? [], 'id'))->toContain($scene->jobId)
        ->and(customerMemoryPromptWithoutOpenJobs($prompt))->not->toContain($scene->jobId)
        ->and(array_diff(array_merge(...array_map(fn (array $item) => array_keys($item), $memory['items'])), ['about', 'text', 'from', 'valid_until']))->toBe([]);

    foreach ($world['allowed'] as $sentence) {
        expect($prefix)->not->toContain($sentence);
    }
    foreach ($world['denied'] as $sentence) {
        expect($text)->not->toContain($sentence);
    }
}

it('v každém režimu se zákazníkem je v promptu jen to, co o něm řemeslník řekl nebo potvrdil, v popisu místnosti, ne v prefixu', function (bool $phone) {
    if ($phone) {
        PhoneTestMode::register();
    }
    $scene = Appointments::scene();
    $room = (string) CompanyContext::run($scene->company->id, fn () => Room::query()->where('person_id', $scene->customerId)->value('id'));
    $world = customerMemoryWorld($scene, 'Pavel Zedník');
    $modes = customerMemoryModes($scene->company, $room);

    expect(array_map(fn (TurnMode $mode) => $mode->mode(), $modes))->toContain($phone ? AssistantMode::Phone : AssistantMode::Customer);

    foreach ($modes as $mode) {
        expectOnlyCustomerFacts(customerMemoryAsk($scene->company, $room, $mode->mode()), $world, $scene);
    }
})->with(['zákazník' => false, 'hovor' => true]);

it('rozběhnutý tah nad místností přesměrovanou k zákazníkovi ví jen to, co o něm řemeslník řekl nebo potvrdil', function () {
    $scene = Appointments::scene();
    $world = customerMemoryWorld($scene, 'Pavel Zedník');
    $origin = (string) Rooms::sms($scene->company, null, 'Kolik to stojí?')->roomId;
    expect(CompanyActions::run($scene->company, new AssignRoom($origin, $scene->customerId))->ok())->toBeTrue()
        ->and(Rooms::room($scene->company, $origin)->assigned_room_id)->not->toBeNull();

    $prompt = CompanyContext::run($scene->company->id, function () use ($scene, $origin): Prompt {
        $subject = app(TurnSubjects::class)->get(RoomTurnSubject::NAME);
        $inputs = $subject->inputs($origin, app(TurnModes::class)->of(AssistantMode::Customer)->sources(), null, resume: true);

        return app(TurnContext::class)->build(customerMemoryTurn($scene->company, AssistantMode::Customer, $origin), $subject, $inputs);
    });

    expectOnlyCustomerFacts($prompt, $world, $scene);
});

it('fakt o zakázce nese její název, odkud to Bára ví a dokdy to platí; fakt o zákazníkovi jeho jméno ani číslo nenese', function () {
    $scene = Appointments::scene();
    $room = (string) CompanyContext::run($scene->company->id, fn () => Room::query()->where('person_id', $scene->customerId)->value('id'));
    Memories::remember($scene->company, 'Zvonit dvakrát.', 'person', $scene->customerId);
    Memories::remember($scene->company, 'Platí hotově.', 'person', $scene->customerId, origin: 'from_customer');
    // Tah si čas startu bere z databáze, a ta zmrazené hodiny nezná: konec platnosti musí být po skutečném dnešku.
    CompanyActions::run($scene->company, new RememberMemory('job', $scene->jobId, 'fact', 'Do pátku jsou klíče u sousedky.', 'said', validUntil: '2099-01-02T18:00:00+01:00'));

    $items = array_column(customerMemoryRoom(customerMemoryAsk($scene->company, $room, AssistantMode::Customer))['memory']['items'], null, 'text');

    expect($items['Zvonit dvakrát.'])->toBe(['text' => 'Zvonit dvakrát.', 'from' => 'řekl ti to někdo z firmy, ne ten, s kým teď mluvíš, 9. 11. 2026'])
        ->and($items['Platí hotově.'])->toBe(['text' => 'Platí hotově.', 'from' => 'řekl to zákazník, řemeslník potvrdil, 9. 11. 2026'])
        ->and($items['Do pátku jsou klíče u sousedky.'])->toBe([
            'about' => 'Koupelna Nováková',
            'text' => 'Do pátku jsou klíče u sousedky.',
            'from' => 'řekl ti to někdo z firmy, ne ten, s kým teď mluvíš, 9. 11. 2026',
            'valid_until' => 'pátek 2. 1. 2099, 18:00',
        ]);
});

it('kdo o sobě nic potvrzeného nemá, má paměť prázdnou a prompt beze stopy', function () {
    $scene = Appointments::scene();
    $room = (string) CompanyContext::run($scene->company->id, fn () => Room::query()->where('person_id', $scene->customerId)->value('id'));
    Memories::remember($scene->company, 'Asi má psa.', 'person', $scene->customerId, origin: 'observed');
    Memories::remember($scene->company, 'Lepidlo bereme u Nováka.');

    $prompt = customerMemoryAsk($scene->company, $room, AssistantMode::Customer);

    expect($prompt->stablePrefix)->toHaveCount(3)
        ->and(customerMemoryRoom($prompt)['memory'])->toBe([])
        ->and(customerMemoryPrompt($prompt))->not->toContain('Co si pamatuješ');
});

it('skryté číslo bez člověka nedostane nic, i když Bára o lidech, zakázkách i firmě něco ví', function () {
    $scene = Appointments::scene();
    Memories::remember($scene->company, 'Zvonit dvakrát.', 'person', People::create($scene->company, 'Jan Malý', '602111222'));
    Memories::remember($scene->company, 'Klíče jsou pod rohožkou.', 'job', $scene->jobId);
    Memories::remember($scene->company, 'Lepidlo bereme u Nováka.');
    Memories::remember($scene->company, 'Kolínko je přechodová lišta.', 'tradesman', $scene->workerId, 'vocabulary');
    $hidden = (string) Rooms::sms($scene->company, null, 'Kolik to stojí?')->roomId;

    $prompt = customerMemoryAsk($scene->company, $hidden, AssistantMode::Customer);

    expect($prompt->stablePrefix)->toHaveCount(3)
        ->and(customerMemoryRoom($prompt)['memory'])->toBe([]);

    foreach (['Zvonit dvakrát.', 'Klíče jsou pod rohožkou.', 'Lepidlo bereme u Nováka.', 'Kolínko je přechodová lišta.', 'Co si pamatuješ'] as $sentence) {
        expect(customerMemoryPrompt($prompt))->not->toContain($sentence);
    }
});
