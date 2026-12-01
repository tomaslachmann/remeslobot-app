<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Tools\GetRecord\GetRecordTool;
use App\Domain\Assistant\Tools\ListRecords\ListRecordsTool;
use App\Domain\Assistant\Tools\SearchRecords\SearchRecordsTool;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Drawer\Records\RecordKinds;
use App\Domain\Drawer\Records\RecordPage;
use App\Domain\Drawer\Records\RecordRow;
use App\Domain\Drawer\Records\TextQuery;
use App\Domain\Memories\Actions\RememberMemory;
use App\Support\Tenancy\CompanyContext;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\PhoneTestMode;
use Tests\Support\Assistant\RecordTools;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Memories;
use Tests\Support\People;
use Tests\Support\Proposals;

/*
 * Druh záznamu `memories` (#851) přes registr a čtecí nástroje (#843): Bára dohledá, co si
 * pamatuje. Co už nedrží (zapomenuté i nahrazené opravou), se neukáže nikdy, ani jako prázdný
 * řádek a ani s filtry; paměť druhé firmy a paměť o kolegovi také ne. Zákazník ani telefon se
 * k paměti nástroji nedostanou. Stránkování, limit hledání a izolaci firem zkouší s ostatními
 * druhy `RecordKindContractTest`.
 */

uses(CleanDatabase::class);

beforeEach(fn () => TradesmanTurns::install());

/**
 * Čtení pamětí přes registr ve firmě scény; nečte-li někdo jiný, pak Bára za řemeslníka scény.
 *
 * @template T
 *
 * @param  Closure(RecordKinds, Actor): T  $read
 * @return T
 */
function inMemories(Appointments $scene, Closure $read, ?Actor $actor = null): mixed
{
    return CompanyContext::run($scene->company->id, fn () => $read(app(RecordKinds::class), $actor ?? $scene->assistantFor()));
}

/**
 * @param  array<string, mixed>  $filters
 */
function memoriesFound(Appointments $scene, string $text, array $filters = [], ?Actor $actor = null): RecordPage
{
    return inMemories($scene, fn (RecordKinds $kinds, Actor $as) => $kinds->search(new TextQuery($text), $kinds->query('memories', $filters), $as), $actor);
}

/**
 * @param  array<string, mixed>  $filters
 */
function memoriesListed(Appointments $scene, array $filters = [], ?Actor $actor = null): RecordPage
{
    return inMemories($scene, fn (RecordKinds $kinds, Actor $as) => $kinds->list($kinds->query('memories', $filters), $as), $actor);
}

/**
 * @return array<string, mixed>|null
 */
function memoryRead(Appointments $scene, string $id, ?Actor $actor = null): ?array
{
    return inMemories($scene, fn (RecordKinds $kinds, Actor $as) => $kinds->read("memories/{$id}", $as), $actor);
}

/**
 * Texty pamětí na stránce, jak jdou za sebou.
 *
 * @return list<string>
 */
function memoryTexts(RecordPage $page): array
{
    return array_map(fn (RecordRow $row) => $row->title, $page->items);
}

it('„kotel tekl“ najde paměť „U Svobodů tekl kotel.“: slova v jiném pořadí, bez háčků a velkými písmeny', function () {
    $scene = Appointments::scene();
    $id = Memories::id(Memories::remember($scene->company, 'U Svobodů tekl kotel.', 'job', $scene->jobId));
    Memories::remember($scene->company, 'Zvonit dvakrát, mají psa.', 'person', $scene->customerId);

    $found = memoriesFound($scene, 'kotel tekl');

    expect(memoryTexts($found))->toBe(['U Svobodů tekl kotel.'])
        ->and($found->count)->toBe(1)
        ->and($found->items[0]->address->toString())->toBe("memories/{$id}")
        // Pod větou je, o čem paměť je: zakázka scény.
        ->and($found->items[0]->subtitle)->toBe(memoryRead($scene, $id)['subject']['title'] ?? null)->not->toBeNull()
        ->and(memoryTexts(memoriesFound($scene, 'svobodu')))->toBe(['U Svobodů tekl kotel.'])
        ->and(memoryTexts(memoriesFound($scene, 'TEKL')))->toBe(['U Svobodů tekl kotel.'])
        ->and(memoryTexts(memoriesFound($scene, 'kotel prasklý')))->toBe([]);
});

it('zapomenutá paměť se neukáže v hledání, výpisu ani čtení, ani jako prázdný řádek a ani s filtry', function () {
    $scene = Appointments::scene();
    $forgotten = Memories::id(Memories::remember($scene->company, 'Klíče jsou pod rohožkou.', 'job', $scene->jobId));
    $kept = Memories::id(Memories::remember($scene->company, 'Zvonit dvakrát.', 'job', $scene->jobId));
    Memories::forget($scene->company, $forgotten);

    // Kostra v tabulce zůstala (subjekt, druh), jen bez textu.
    expect(Memories::stored($scene->company, $forgotten))->toMatchArray(['text' => null, 'job_id' => $scene->jobId, 'kind' => 'fact'])
        ->and(memoriesFound($scene, 'klíče rohožka')->toArray())->toBe(['items' => [], 'count' => 0, 'next_cursor' => null])
        ->and(memoryTexts(memoriesListed($scene)))->toBe(['Zvonit dvakrát.'])
        ->and(memoriesListed($scene)->count)->toBe(1)
        ->and(memoryRead($scene, $forgotten))->toBeNull()
        ->and(memoryRead($scene, $kept)['text'] ?? null)->toBe('Zvonit dvakrát.');

    foreach ([['job_id' => $scene->jobId], ['subject' => 'job'], ['kind' => 'fact'], ['from' => '2000-01-01', 'to' => '2100-01-01']] as $filters) {
        expect(memoryTexts(memoriesListed($scene, $filters)))->toBe(['Zvonit dvakrát.'], json_encode($filters))
            ->and(memoriesFound($scene, 'klíče', $filters)->count)->toBe(0, json_encode($filters));
    }
});

it('paměť nahrazená opravou se neukáže, i když jí text zůstal; najde se jen opravené znění', function () {
    $scene = Appointments::scene();
    $old = Memories::id(Memories::remember($scene->company, 'Novák odpovídá až večer.', 'person', $scene->customerId));
    $new = Memories::id(Memories::remember($scene->company, 'Novák odpovídá hned.', 'person', $scene->customerId, supersedes: $old));

    // Staré znění má text dál (historie do „tohle zapomeň“), Bára ho ale nedrží.
    expect(Memories::stored($scene->company, $old)['text'])->toBe('Novák odpovídá až večer.')
        ->and(memoryTexts(memoriesFound($scene, 'Novák odpovídá')))->toBe(['Novák odpovídá hned.'])
        ->and(memoriesFound($scene, 'večer')->count)->toBe(0)
        ->and(memoryTexts(memoriesListed($scene, ['person_id' => $scene->customerId])))->toBe(['Novák odpovídá hned.'])
        ->and(memoryRead($scene, $old))->toBeNull()
        ->and(memoryRead($scene, $new))->not->toBeNull();
});

it('filtruje podle toho, o kom nebo o čem paměť je, co je zač a kdy si ji Bára zapamatovala', function () {
    $this->travelTo(Appointments::at('2026-10-05 10:00'));
    $scene = Appointments::scene();
    $other = $scene->otherCustomer();
    Memories::remember($scene->company, 'Zvonit dvakrát.', 'person', $scene->customerId);
    Memories::remember($scene->company, 'Volat jen dopoledne.', 'person', $other->customerId, 'preference');
    $this->travelTo(Appointments::at('2026-10-20 00:30'));
    Memories::remember($scene->company, 'Klíče jsou pod rohožkou.', 'job', $scene->jobId);
    Memories::remember($scene->company, 'Lepidlo nechat v garáži.', 'job', $other->jobId);
    Memories::remember($scene->company, 'Kolínko je přechodová lišta.', 'tradesman', $scene->workerId, 'vocabulary', actor: $scene->tradesman());
    Memories::remember($scene->company, 'Materiál bereme u Hornbachu.');
    $this->travelTo(Appointments::at('2026-11-09 10:00'));

    // K člověku patří i to, co Bára ví o jeho zakázkách; zakázka jiného zákazníka ne.
    expect(memoryTexts(memoriesListed($scene, ['person_id' => $scene->customerId])))->toBe(['Klíče jsou pod rohožkou.', 'Zvonit dvakrát.'])
        ->and(memoryTexts(memoriesListed($scene, ['person_id' => $other->customerId])))->toBe(['Lepidlo nechat v garáži.', 'Volat jen dopoledne.'])
        ->and(memoryTexts(memoriesFound($scene, 'klíče rohožka', ['person_id' => $scene->customerId])))->toBe(['Klíče jsou pod rohožkou.'])
        ->and(memoriesFound($scene, 'klíče rohožka', ['person_id' => $other->customerId])->count)->toBe(0)
        ->and(memoryTexts(memoriesListed($scene, ['person_id' => $scene->customerId, 'subject' => 'person'])))->toBe(['Zvonit dvakrát.'])
        // K zakázce patří i to, co Bára ví o jejím zákazníkovi, stejně jako se jí to u zakázky vybaví.
        ->and(memoryTexts(memoriesListed($scene, ['job_id' => $scene->jobId])))->toBe(['Klíče jsou pod rohožkou.', 'Zvonit dvakrát.'])
        ->and(memoryTexts(memoriesListed($scene, ['job_id' => $scene->jobId, 'subject' => 'job'])))->toBe(['Klíče jsou pod rohožkou.'])
        ->and(memoryTexts(memoriesListed($scene, ['subject' => 'tradesman'])))->toBe(['Kolínko je přechodová lišta.'])
        ->and(memoryTexts(memoriesListed($scene, ['subject' => 'none'])))->toBe(['Materiál bereme u Hornbachu.'])
        ->and(memoriesListed($scene, ['subject' => 'person'])->count)->toBe(2)
        ->and(memoryTexts(memoriesListed($scene, ['kind' => 'preference'])))->toBe(['Volat jen dopoledne.'])
        ->and(memoryTexts(memoriesListed($scene, ['kind' => 'vocabulary'])))->toBe(['Kolínko je přechodová lišta.'])
        // Období je v pásmu firmy a „do“ je včetně: půl hodiny po půlnoci patří do 20. 10.
        ->and(memoriesListed($scene, ['to' => '2026-10-19'])->count)->toBe(2)
        ->and(memoriesListed($scene, ['from' => '2026-10-20', 'to' => '2026-10-20'])->count)->toBe(4)
        // Filtry platí i při hledání textem.
        ->and(memoriesFound($scene, 'zvonit', ['person_id' => $other->customerId])->count)->toBe(0)
        ->and(memoryTexts(memoriesFound($scene, 'zvonit', ['person_id' => $scene->customerId, 'kind' => 'fact'])))->toBe(['Zvonit dvakrát.'])
        ->and(memoriesListed($scene)->count)->toBe(6);
});

it('výpis jde od nejnovější; stejně silné shody hledání od nejnovější a při stejném čase podle id', function () {
    $this->travelTo(Appointments::at('2026-10-05 10:00'));
    $scene = Appointments::scene();
    $oldest = Memories::id(Memories::remember($scene->company, 'Kotel u Svobodů tekl.'));
    $this->travelTo(Appointments::at('2026-10-06 10:00'));
    $twins = [Memories::id(Memories::remember($scene->company, 'Kotel u Malých je nový.')), Memories::id(Memories::remember($scene->company, 'Kotel u Nováků hučí.'))];
    Memories::remember($scene->company, 'Zvonit dvakrát.');
    $this->travelTo(Appointments::at('2026-10-07 10:00'));
    $newest = Memories::id(Memories::remember($scene->company, 'Kotel u Dvořáků je plynový.'));
    rsort($twins);
    $address = fn (string $id): string => "memories/{$id}";
    $addresses = fn (RecordPage $page): array => array_map(fn (RecordRow $row) => $row->address->toString(), $page->items);

    // Všechny čtyři věty mají slovo „kotel“ celé, shoda je stejně silná.
    expect($addresses(memoriesFound($scene, 'kotel')))->toBe(array_map($address, [$newest, ...$twins, $oldest]))
        ->and(memoryTexts(memoriesListed($scene))[0])->toBe('Kotel u Dvořáků je plynový.')
        ->and(array_last(memoryTexts(memoriesListed($scene))))->toBe('Kotel u Svobodů tekl.')
        ->and(memoriesListed($scene)->items[0]->date?->toIso8601String())->toBe('2026-10-07T10:00:00+02:00');
});

it('pod větou je jméno člověka a dokdy paměť platí; prošlou Bára dál drží, řádek ale říká, že už neplatí', function () {
    $this->travelTo(Appointments::at('2026-11-02 10:00'));
    $scene = Appointments::scene();
    $maly = People::create($scene->company, 'Karel Malý', '+420777000111');
    $until = fn (string $text, string $local) => Memories::id(CompanyActions::run(
        $scene->company,
        new RememberMemory('person', $maly, 'fact', $text, 'said', validUntil: Appointments::at($local)->toIso8601String()),
        actor: $scene->tradesman(),
    ));
    $expired = $until('Do pátku je na dovolené.', '2026-11-06 18:00');
    $until('Do Vánoc chce mít hotovo.', '2026-12-24 12:00');
    Memories::remember($scene->company, 'Zvonit dvakrát.', 'person', $maly);
    $this->travelTo(Appointments::at('2026-11-09 10:00'));

    $subtitles = fn (RecordPage $page): array => array_column(array_map(fn (RecordRow $row) => $row->toArray(), $page->items), 'subtitle', 'title');

    // Všechny tři vznikly ve stejný okamžik, pořadí výpisu je podle id: porovnává se věta s podtitulkem, ne pořadí.
    expect($subtitles(memoriesListed($scene, ['person_id' => $maly])))->toEqual([
        'Do pátku je na dovolené.' => 'Karel Malý, platilo do 6. 11. 2026 18:00, už neplatí',
        'Do Vánoc chce mít hotovo.' => 'Karel Malý, platí do 24. 12. 2026 12:00',
        'Zvonit dvakrát.' => 'Karel Malý',
    ])
        ->and($subtitles(memoriesFound($scene, 'dovolené')))->toBe(['Do pátku je na dovolené.' => 'Karel Malý, platilo do 6. 11. 2026 18:00, už neplatí'])
        ->and(memoryRead($scene, $expired))->toMatchArray(['text' => 'Do pátku je na dovolené.', 'valid_until' => '2026-11-06T18:00:00+01:00']);

    // Přesně v okamžiku konce už paměť neplatí.
    $this->travelTo(Appointments::at('2026-12-24 12:00'));

    expect($subtitles(memoriesFound($scene, 'Vánoc')))->toBe(['Do Vánoc chce mít hotovo.' => 'Karel Malý, platilo do 24. 12. 2026 12:00, už neplatí']);
});

it('čte paměť celou s původem a s adresou toho, o kom nebo o čem je', function () {
    $this->travelTo(Appointments::at('2026-10-05 10:00'));
    $scene = Appointments::scene();
    $aboutPerson = Memories::id(Memories::remember($scene->company, 'Zvonit dvakrát.', 'person', $scene->customerId, origin: 'onboarding'));
    $aboutJob = Memories::id(Memories::remember($scene->company, 'Klíče jsou pod rohožkou.', 'job', $scene->jobId));
    $loose = Memories::id(Memories::remember($scene->company, 'Materiál bereme u Hornbachu.', kind: 'preference'));

    $person = memoryRead($scene, $aboutPerson) ?? [];

    expect(array_diff_key($person, ['subject' => true]))->toBe([
        'address' => "memories/{$aboutPerson}",
        'text' => 'Zvonit dvakrát.',
        'kind' => 'fact',
        'origin' => 'onboarding',
        'remembered_at' => '2026-10-05T10:00:00+02:00',
        'valid_until' => null,
    ])
        ->and($person['subject'])->toMatchArray(['type' => 'person', 'address' => "people/{$scene->customerId}"])
        ->and(memoryRead($scene, $aboutJob)['subject'] ?? null)->toMatchArray(['type' => 'job', 'address' => "jobs/{$scene->jobId}"])
        ->and(memoryRead($scene, $loose))->toMatchArray(['kind' => 'preference', 'origin' => 'said', 'subject' => ['type' => 'none']]);
});

it('paměť o řemeslníkovi dostane jen ten, o kom je; kolega ani ten, kdo za nikoho nejedná, ne', function () {
    $scene = Appointments::scene();
    $colleague = Companies::user();
    Companies::addMember($scene->company, $colleague, 'member');
    $mine = Memories::id(Memories::remember($scene->company, 'Mezi 12 a 13 má klid.', 'tradesman', $scene->workerId, 'preference', actor: $scene->tradesman()));
    Memories::remember($scene->company, 'Zvonit dvakrát.', 'person', $scene->customerId);
    $asColleague = Actor::assistantFor($scene->company->id, $colleague->id);

    $found = memoriesFound($scene, 'klid');

    expect(memoryTexts($found))->toBe(['Mezi 12 a 13 má klid.'])
        ->and($found->items[0]->subtitle)->toBeNull()
        ->and(memoryRead($scene, $mine)['subject'] ?? null)->toBe(['type' => 'tradesman']);

    // Co Bára ví o firmě, lidech a zakázkách, vidí oba; o řemeslníkovi jen on sám.
    foreach ([$asColleague, $scene->assistant(), $scene->system()] as $other) {
        expect(memoriesFound($scene, 'klid', actor: $other)->count)->toBe(0)
            ->and(memoryTexts(memoriesListed($scene, actor: $other)))->toBe(['Zvonit dvakrát.'])
            ->and(memoriesListed($scene, ['subject' => 'tradesman'], $other)->count)->toBe(0)
            ->and(memoryRead($scene, $mine, $other))->toBeNull();
    }
});

it('paměť firmy B hledaná z firmy A se nenajde a read vrátí null', function () {
    $a = Appointments::scene();
    $b = Appointments::scene(Companies::create('Novák instalace'), '777999888');
    Memories::remember($a->company, 'U Svobodů tekl kotel.');
    $foreign = Memories::id(Memories::remember($b->company, 'U Malých tekl kotel.', 'person', $b->customerId));
    Memories::remember($b->company, 'Klíče jsou u sousedů.', 'job', $b->jobId);

    expect(memoryTexts(memoriesFound($a, 'kotel')))->toBe(['U Svobodů tekl kotel.'])
        ->and(memoriesListed($a)->count)->toBe(1)
        ->and(memoriesListed($a, ['person_id' => $b->customerId])->count)->toBe(0)
        // Zakázka cizí firmy nepropustí ani ji, ani jejího zákazníka.
        ->and(memoriesListed($a, ['job_id' => $b->jobId])->count)->toBe(0)
        ->and(memoryTexts(memoriesListed($b, ['job_id' => $b->jobId])))->toBe(['Klíče jsou u sousedů.', 'U Malých tekl kotel.'])
        ->and(memoryRead($a, $foreign))->toBeNull()
        ->and(memoryRead($b, $foreign)['text'] ?? null)->toBe('U Malých tekl kotel.');
});

it('„co jsem si poznamenal k Malému“: Bára si paměti o člověku vypíše nástrojem a hledání bez druhu je najde mezi ostatními záznamy', function () {
    $scene = Appointments::scene();
    $id = Memories::id(Memories::remember($scene->company, 'U Malých tekl kotel.', 'person', $scene->customerId));
    BlindFake::knows($scene->customerId, 'člověk z přípravy testu; Bára ho má z hledání lidí, test ten krok vynechává');
    BlindFake::knows($id, 'paměť z výsledku výpisu a hledání v předchozích zprávách; čtení je samostatný tah, adresu z paměti nástrojů bere ToolMemoryDrawerTest');

    $listed = RecordTools::body(RecordTools::ask($scene, ListRecordsTool::NAME, ['kind' => 'memories', 'filters' => ['person_id' => $scene->customerId]])['text']);
    $found = RecordTools::body(RecordTools::ask($scene, SearchRecordsTool::NAME, ['query' => 'kotel tekl'])['text']);
    $read = RecordTools::body(RecordTools::ask($scene, GetRecordTool::NAME, ['address' => "memories/{$id}"])['text']);

    expect(array_column($listed['items'], 'title', 'address'))->toBe(["memories/{$id}" => 'U Malých tekl kotel.'])
        ->and(array_column($found['items'], 'address'))->toBe(["memories/{$id}"])
        ->and($found['counts']['memories'])->toBe(1)
        ->and($read['record'])->toMatchArray(['text' => 'U Malých tekl kotel.', 'origin' => 'said'])
        // Paměť je v přihrádce Dohody, ne v Zápisníku: tam Bára řemeslníka pošle.
        ->and(app(TurnTools::class)->get(SearchRecordsTool::NAME)->definition()->description)->toContain('memories (přihrádka agreements): person_id, job_id, from, to')
        ->and(app(RecordKinds::class)->get('memories')->section())->toBe('agreements');
});

it('v tahu zákazníka ani v hovoru paměť přes nástroje nejde: brána volání odmítne a text paměti se k modelu nedostane', function (string $tool, array $input, AssistantMode $mode) {
    $scene = Appointments::scene();
    // Vlastní postřeh Báry před zákazníka nepatří ani v popisu místnosti (#903): k modelu by se dostal jen nástrojem.
    $id = Memories::id(Memories::remember($scene->company, 'U Malých tekl kotel.', 'person', $scene->customerId, origin: 'observed'));
    Turns::registerTestModules();
    Proposals::registerTestModules();
    if ($mode === AssistantMode::Phone) {
        PhoneTestMode::register();
    }
    $input = array_map(fn (mixed $value) => $value === ':address' ? "memories/{$id}" : $value, $input);
    BlindFake::knows($id, 'schválně adresa paměti, kterou tah nemá jak znát: brána volání odmítne, protože tah nástroj nemá');
    $model = FakeModel::swap([Reply::withToolCall($tool, $input, id: 'call_records'), Reply::withText('Zeptám se řemeslníka.'), ReplyTurns::forcedFails()]);

    Turns::run($scene->company, HoldTurns::room($scene), $mode);
    $result = RecordTools::results($model)[0];

    expect(array_column(Turns::all($scene->company), 'mode'))->toBe([$mode->value])
        ->and($result['error'])->toBeTrue()
        ->and($result['text'])->toBe("Nástroj {$tool} tu nemáš. Pokračuj bez něj.")
        ->and(Turns::steps($scene->company))->toContain('gate_decision:reject')->not->toContain('gate_decision:execute')
        ->and(json_encode($model->prompts(), JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR))->not->toContain('tekl kotel');
})->with([
    'hledání' => [SearchRecordsTool::NAME, ['query' => 'kotel', 'kinds' => ['memories']]],
    'výpis' => [ListRecordsTool::NAME, ['kind' => 'memories']],
    'čtení' => [GetRecordTool::NAME, ['address' => ':address']],
])->with(['zákazník' => AssistantMode::Customer, 'hovor' => AssistantMode::Phone]);
