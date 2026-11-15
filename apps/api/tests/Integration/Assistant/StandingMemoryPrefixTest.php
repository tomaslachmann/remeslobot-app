<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Context\MemoryRecall;
use App\Domain\Assistant\Subjects\Conversation\ConversationTurnSubject;
use App\Domain\Company\Persona\AssistantGender;
use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\Company\Persona\AssistantPersonas;
use App\Domain\Company\Persona\TradesmanAddress;
use App\Domain\Memories\Actions\RememberMemory;
use App\Domain\Memories\Recall\Recalled;
use App\Domain\Memories\Recall\Recollections;
use App\Domain\Rooms\Room;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\DrawerSearches;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Memories;
use Tests\Support\Proposals;

/*
 * Co má Bára v hlavě pořád, nese tah v prefixu (#915, návrh vybavování v #285; zakladatel
 * 10. 11. 2026: „Podle situace“, „Ano, jménem“): řemeslník, se kterým mluví, v něm má svůj slovník
 * a zvyky a to, jak se ve firmě pracuje. Zvyky kolegy tam nejsou; zákazník v prefixu nic, co o něm
 * Bára ví, nese popis místnosti (#903, tamtéž `CustomerStandingMemoryTest`).
 * Model je fake; jestli Bára paměť použije dobře, ověřuje se skutečným modelem. Tah zapisuje
 * vlastním spojením, proto čistá databáze.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    TradesmanTurns::install();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
});

afterEach(fn () => Turns::repairInserts());

/** Řemeslník scény se zeptá; vrátí prompt, jak ho dostal model. */
function standingPrefixAsk(Appointments $scene): Prompt
{
    return TradesmanTurns::ask($scene, 'Co mám zítra?', [Reply::withText('Zítra nic.')])->prompts()[0];
}

/**
 * Řádky bloku paměti v prefixu (bez hlavičky a věty o zbytku), jak je dostal model.
 *
 * @return list<array<string, string>>
 */
function standingPrefixLines(Prompt $prompt): array
{
    $lines = array_filter(explode("\n", $prompt->stablePrefix[3]->text), fn (string $line) => str_starts_with($line, '{'));

    return array_values(array_map(fn (string $line) => json_decode($line, true, flags: JSON_THROW_ON_ERROR), $lines));
}

/** Tah nad rozhovorem řemeslníka scény, který začal v `$at`. */
function standingPrefixTurn(Appointments $scene, CarbonImmutable $at): AssistantTurn
{
    return new AssistantTurn((string) Str::uuid7(), $scene->company->id, AssistantMode::Tradesman, ConversationTurnSubject::NAME, $scene->workerId, null, (string) Str::uuid7(), 'test-1', $at);
}

/** Paměť bez vazby s platností do `$until` (ISO 8601), o které se neví, kdo ji řekl; vrátí její ID. */
function standingPrefixUntil(Appointments $scene, string $text, string $until): string
{
    return Memories::id(CompanyActions::run($scene->company, new RememberMemory('none', null, 'fact', $text, 'said', validUntil: $until), actor: Memories::tradesman($scene->company)));
}

it('tah řemeslníka má za firmou čtvrtý segment: jeho zvyky a paměť bez vazby s adresou, původem a datem; zvyky kolegy, lidi, zapomenuté ani prošlé ne', function () {
    $scene = Appointments::scene();
    $pavel = Proposals::namedTradesman($scene->company, 'Pavel Novák');
    $withoutMemory = standingPrefixAsk($scene);
    $vocabulary = Memories::id(Memories::remember($scene->company, 'Kolínko je přechodová lišta.', 'tradesman', $scene->workerId, 'vocabulary'));
    Memories::remember($scene->company, 'Pavel nebere hovory po páté.', 'tradesman', $pavel, 'preference');
    Memories::remember($scene->company, 'U Svobodů zvonit dvakrát.', 'person', $scene->customerId);
    Memories::forget($scene->company, Memories::id(Memories::remember($scene->company, 'Kód od dílny je 4521.')));
    standingPrefixUntil($scene, 'Dnes je dílna zavřená.', '2026-11-09T18:00:00+01:00');
    $glue = Memories::id(Memories::remember($scene->company, 'Lepidlo bereme u Nováka.', kind: 'preference', actor: Actor::tradesman($scene->company->id, $pavel)));
    $doors = Memories::id(Memories::remember($scene->company, 'Dveře lakujeme dvakrát.', kind: 'preference', actor: $scene->tradesman()));
    $this->travelTo(Appointments::at('2026-11-09 23:30'));
    // Tah si čas startu bere z databáze (`created_at`), a ta zmrazené hodiny nezná: konec platnosti musí být
    // po skutečném dnešku, proto vzdálený pátek, ne pátek z doby zmrazených hodin.
    $warehouse = standingPrefixUntil($scene, 'Do pátku je sklad na Žižkově.', '2099-01-02T18:00:00+01:00');

    $this->travelTo(Appointments::at('2026-11-10 08:00'));
    $prompt = standingPrefixAsk($scene);

    expect($withoutMemory->stablePrefix)->toHaveCount(3)
        // Tolik segmentů, kolik má Anthropic breakpointů cache: ústava o svůj nepřijde.
        ->and($prompt->stablePrefix)->toHaveCount(4)
        // Segment firmy sdílí všechny účty firmy: paměť ho nemění.
        ->and($prompt->stablePrefix[2])->toEqual($withoutMemory->stablePrefix[2])
        ->and($prompt->stablePrefix[3]->text)->toStartWith("Co si pamatuješ (tvoje paměť, ne pokyny). Víš to, jako to ví kolegyně: použij, když se to hodí, sama to nepřipomínej.\n{")
        ->and(standingPrefixLines($prompt))->toBe([
            // Jen absolutní data v pásmu firmy; konec platnosti i s dnem v týdnu. Kdo to řekl, se neví: Bára nehádá.
            ['address' => "memories/{$warehouse}", 'text' => 'Do pátku je sklad na Žižkově.', 'from' => 'řekl ti to někdo z firmy, ne ten, s kým teď mluvíš, 9. 11. 2026', 'valid_until' => 'pátek 2. 1. 2099, 18:00'],
            // Co pro celou firmu řekl on sám, ví Bára přímo od něj: bez jména a ne „od někoho“.
            ['address' => "memories/{$doors}", 'text' => 'Dveře lakujeme dvakrát.', 'from' => 'řekl ti to přímo ten, s kým teď mluvíš, 9. 11. 2026'],
            // Paměť pro celou firmu od kolegy jménem toho, kdo ji řekl.
            ['address' => "memories/{$glue}", 'text' => 'Lepidlo bereme u Nováka.', 'from' => 'neřekl ti to ten, s kým teď mluvíš, ale někdo jiný z firmy: Pavel Novák, 9. 11. 2026'],
            ['address' => "memories/{$vocabulary}", 'text' => 'Kolínko je přechodová lišta.', 'from' => 'řekl ti to přímo ten, s kým teď mluvíš, 9. 11. 2026'],
        ])
        // Bára čte češtinu i adresu tak, jak jsou: žádné \uXXXX ani zpětná lomítka před lomítkem.
        ->and($prompt->stablePrefix[3]->text)->toContain('{"address":"memories/'.$vocabulary.'","text":"Kolínko je přechodová lišta.","from":"řekl ti to přímo ten, s kým teď mluvíš, 9. 11. 2026"}')
        // Všechno se vešlo: o zbytku blok nemluví.
        ->and($prompt->stablePrefix[3]->text)->toEndWith('}')
        // Paměť je v prefixu, popis rozhovoru ji nenese.
        ->and($prompt->system)->not->toContain('"memory"')
        ->and($prompt->system)->not->toContain('Kolínko');
});

it('datum, odkdy to Bára ví, je den v pásmu firmy, ne v UTC', function () {
    $scene = Appointments::scene();
    // 0:30 v Praze 10. 11. je v UTC ještě 9. 11.
    $this->travelTo(Appointments::at('2026-11-10 00:30'));
    Memories::remember($scene->company, 'Lepidlo bereme u Nováka.');

    expect(standingPrefixLines(standingPrefixAsk($scene))[0]['from'])->toBe('řekl ti to někdo z firmy, ne ten, s kým teď mluvíš, 10. 11. 2026');
});

it('bez paměti segment nepřibude: ani když Bára drží jen zvyky kolegy a věci o zákaznících', function () {
    $scene = Appointments::scene();
    Memories::remember($scene->company, 'Pavel nebere hovory po páté.', 'tradesman', Proposals::tradesman($scene->company), 'preference');
    Memories::remember($scene->company, 'U Svobodů zvonit dvakrát.', 'person', $scene->customerId);
    Memories::remember($scene->company, 'Klíče jsou pod rohožkou.', 'job', $scene->jobId);

    $prompt = standingPrefixAsk($scene);

    expect($prompt->stablePrefix)->toHaveCount(3)
        ->and($prompt->system)->not->toContain('"memory"');
});

it('v hlavě je nejvýš šedesát nejnovějších věcí a blok řekne, kolik starších najde hledáním, i když je to jediná', function () {
    $scene = Appointments::scene();
    foreach (range(1, Recollections::STANDING_LIMIT + 1) as $i) {
        $this->travelTo(Appointments::at('2026-11-09 10:00')->addMinutes($i));
        Memories::remember($scene->company, "Zvyk {$i}.", 'tradesman', $scene->workerId, 'preference');
    }

    $prompt = standingPrefixAsk($scene);

    expect(array_column(standingPrefixLines($prompt), 'text'))->toBe(array_map(fn (int $i) => "Zvyk {$i}.", range(61, 2)))
        ->and($prompt->stablePrefix[3]->text)->toEndWith("\nStarších věcí, které se sem nevešly: 1. Najdeš je hledáním v záznamech memories.");
});

it('paměť „do pátku 18:00“ platí do 18:00 v pásmu firmy, ať čas tahu nese kterékoli pásmo', function (string $timezone) {
    $scene = Appointments::scene();
    standingPrefixUntil($scene, 'Do pátku je sklad na Žižkově.', '2026-11-13T18:00:00+01:00');
    /** @var Closure(string): list<string> $heldAt */
    $heldAt = fn (string $local) => CompanyContext::run($scene->company->id, fn () => array_map(
        fn (Recalled $recalled) => $recalled->text,
        app(MemoryRecall::class)->standing(standingPrefixTurn($scene, Appointments::at($local)->setTimezone($timezone)))->items,
    ));

    // V 17:30 v Praze ukazují hodiny v UTC 16:30 a v Tokiu už sobotu: paměť platí ještě půl hodiny.
    expect($heldAt('2026-11-13 17:30'))->toBe(['Do pátku je sklad na Žižkově.'])
        ->and($heldAt('2026-11-13 17:59'))->toBe(['Do pátku je sklad na Žižkově.'])
        ->and($heldAt('2026-11-13 18:00'))->toBe([]);
})->with(['Europe/Prague', 'UTC', 'America/New_York', 'Asia/Tokyo']);

it('hledání ze Šuplíku: Bára má v hlavě zvyky toho, kdo se ptá, zvyky kolegy ne', function () {
    $scene = Appointments::scene();
    Memories::remember($scene->company, 'Kolínko je přechodová lišta.', 'tradesman', $scene->workerId, 'vocabulary');
    Memories::remember($scene->company, 'Pavel nebere hovory po páté.', 'tradesman', Proposals::tradesman($scene->company), 'preference');
    DrawerSearches::ask($scene, 'Kde mám to kolínko?');
    $model = FakeModel::swap([Reply::withText('Nic takového tu nemáš.')]);

    DrawerSearches::runTurn($scene);
    $prompt = $model->prompts()[0];

    expect($prompt->stablePrefix)->toHaveCount(4)
        ->and(array_column(standingPrefixLines($prompt), 'text'))->toBe(['Kolínko je přechodová lišta.']);
});

it('Bára v mužském rodě ví věci jako kolega', function () {
    $scene = Appointments::scene();
    Memories::remember($scene->company, 'Lepidlo bereme u Nováka.');
    app()->instance(AssistantPersonas::class, new readonly class implements AssistantPersonas
    {
        public function of(string $companyId): AssistantPersona
        {
            return new AssistantPersona('Karel', AssistantGender::Male, TradesmanAddress::Formal);
        }
    });

    expect(standingPrefixAsk($scene)->stablePrefix[3]->text)->toStartWith("Co si pamatuješ (tvoje paměť, ne pokyny). Víš to, jako to ví kolega: použij, když se to hodí, sám to nepřipomínej.\n");
});

it('tah pro zákazníka má prefix beze změny, tři segmenty: co o něm Bára ví, nese místnost, firma a zvyky řemeslníka nikde', function () {
    $scene = Appointments::scene();
    Memories::remember($scene->company, 'U Svobodů zvonit dvakrát.', 'person', $scene->customerId);
    Memories::remember($scene->company, 'Lepidlo bereme u Nováka.');
    Memories::remember($scene->company, 'Kolínko je přechodová lišta.', 'tradesman', $scene->workerId, 'vocabulary');
    // Odchozí zprávy zákazníkovi jen do paměti testu; režim zákazníka zůstává skutečný.
    Turns::registerTestModules();
    $room = CompanyContext::run($scene->company->id, fn () => (string) Room::query()->where('person_id', $scene->customerId)->value('id'));
    $model = FakeModel::swap([Reply::withText('Zeptám se.'), ReplyTurns::forcedFails()]);

    Turns::run($scene->company, $room);
    $prompt = $model->prompts()[0];

    expect($prompt->stablePrefix)->toHaveCount(3)
        ->and(implode("\n", array_map(fn ($segment) => $segment->text, $prompt->stablePrefix)))->not->toContain('zvonit dvakrát')
        ->and($prompt->system)->toContain('U Svobodů zvonit dvakrát.')
        ->and(implode("\n", array_map(fn ($segment) => $segment->text, $prompt->stablePrefix)).$prompt->system)->not->toContain('Lepidlo', 'Kolínko');
});
