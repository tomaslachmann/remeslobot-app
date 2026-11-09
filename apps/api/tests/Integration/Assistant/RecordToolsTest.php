<?php

use App\Domain\Actions\Risk\Verdict;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Gate\ToolGate;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Assistant\Tools\GetRecord\GetRecordTool;
use App\Domain\Assistant\Tools\ListRecords\ListRecordsTool;
use App\Domain\Assistant\Tools\SearchRecords\SearchRecordsTool;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Events\CueSubject;
use App\Models\User;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\PhoneTestMode;
use Tests\Support\Assistant\ToolClasses;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Jobs;
use Tests\Support\People;
use Tests\Support\Proposals;

/*
 * Obecné čtecí nástroje `search_records`, `list_records` a `get_record` (#843): Bára se dívá do
 * šuplíku ve smyčce tahu, hledá, čte výsledek a upřesňuje. Tabulka testů schválená zakladatelem
 * 9. 11. 2026 (pevná hranice: kdo nástroje dostane): zákazník a telefon nikdy, Hlídač čte jen ve
 * vlastní firmě, filtr mimo schéma druhu je chyba bez čtení, adresa jiné firmy nic nenajde
 * a hledání nad limit se ořízne s počtem a radou zúžit.
 */

uses(CleanDatabase::class);

beforeEach(fn () => TradesmanTurns::install());

/** Vstup, kterým test každý z nástrojů zavolá, když na vstupu nezáleží. */
const RECORD_TOOL_INPUTS = [
    SearchRecordsTool::NAME => ['query' => 'kotel'],
    ListRecordsTool::NAME => ['kind' => 'jobs'],
    GetRecordTool::NAME => ['address' => 'jobs/019a0000-0000-7000-8000-000000000001'],
];

/** Zákazník se jménem a zakázkou u řemeslníka scény. */
function recordToolsCustomer(Appointments $scene, string $name, string $phone, string $job, ?string $address = null): Appointments
{
    $person = People::create($scene->company, $name, $phone);

    return new Appointments($scene->company, $scene->workerId, $person, Jobs::create($scene->company, $person, $job, $address));
}

/**
 * Firma, kde má řemeslník tři Novákovy, každého se zakázkou na kotel z 1. 9. 2026 a jednou
 * zářijovou návštěvou; k tomu zákazníka beze jména se zakázkou bez návštěvy. Dnes je 9. 11. 2026.
 *
 * @return array{scene: Appointments, customers: list<Appointments>, visits: list<string>}
 */
function recordToolsScene(): array
{
    test()->travelTo(Appointments::at('2026-09-01 10:00'));
    $scene = Appointments::scene();
    $customers = [
        recordToolsCustomer($scene, 'Adam Novák', '+420777000001', 'Kotel Dejvice', 'Dejvická 5, Praha'),
        recordToolsCustomer($scene, 'Bedřich Novák', '+420777000002', 'Kotel Břevnov'),
        recordToolsCustomer($scene, 'Cyril Novák', '+420777000003', 'Kotel Střešovice'),
    ];
    $visits = array_map(fn (Appointments $customer, string $day) => $customer->agreed(Appointments::slot("{$day} 08:00")), $customers, ['2026-09-07', '2026-09-08', '2026-09-09']);
    test()->travelTo(Appointments::at('2026-11-09 10:00'));

    return ['scene' => $scene, 'customers' => $customers, 'visits' => $visits];
}

/** Druhá firma se stejným řemeslníkem, svým Novákem, zakázkou na kotel a jeho návštěvou. */
function recordToolsOtherCompany(Appointments $a): Appointments
{
    test()->travelTo(Appointments::at('2026-09-01 10:00'));
    $scene = Appointments::scene(Companies::create('Novák instalace'), '777999888');
    Companies::addMember($scene->company, (new User)->forceFill(['id' => $a->workerId]));
    $b = recordToolsCustomer(new Appointments($scene->company, $a->workerId, $scene->customerId, $scene->jobId), 'Zdeněk Novák', '+420777000009', 'Kotel Bubeneč');
    $b->agreed(Appointments::slot('2026-09-10 08:00'));
    test()->travelTo(Appointments::at('2026-11-09 10:00'));

    return $b;
}

/**
 * Výsledky nástrojů tahu, jak je model dostal, v pořadí volání a bez poznámky o zbývajících voláních.
 *
 * @return list<array{text: string, error: bool}>
 */
function recordToolsResults(FakeModel $model): array
{
    return array_map(function (Prompt $prompt): array {
        $result = array_last($prompt->messages)->content[0];
        $cut = strpos($result->content, "\n\nV tomto tahu");

        return ['text' => $cut === false ? $result->content : substr($result->content, 0, $cut), 'error' => $result->isError];
    }, array_slice($model->prompts(), 1));
}

/**
 * Tah řemeslníka, ve kterém Bára zavolá `$tool` se vstupem `$input`.
 *
 * @return array{text: string, error: bool}
 */
function recordToolsAsk(Appointments $scene, string $tool, array $input): array
{
    return recordToolsResults(TradesmanTurns::ask($scene, 'Podívej se mi na to do šuplíku.', [Reply::withToolCall($tool, $input, id: 'call_records'), Reply::withText('Tady to je.')]))[0];
}

/** @return array<string, mixed> tělo výsledku z obalu se zdrojem */
function recordToolsBody(string $text): array
{
    return json_decode($text, true, flags: JSON_THROW_ON_ERROR)['body'];
}

it('„co jsem dělal v Dejvicích v září“: hledání najde zakázku s adresou a návštěvu, výpis návštěvy zakázky a Bára odpoví textem', function () {
    ['scene' => $scene, 'customers' => [$adam], 'visits' => [$visit]] = recordToolsScene();
    $september = ['from' => '2026-09-01', 'to' => '2026-09-30'];

    $model = TradesmanTurns::ask($scene, 'Co jsem dělal v Dejvicích v září?', [
        Reply::withToolCall(SearchRecordsTool::NAME, ['query' => 'Dejvice', ...$september], id: 'call_search'),
        Reply::withToolCall(ListRecordsTool::NAME, ['kind' => 'visits', 'filters' => ['job_id' => $adam->jobId, ...$september]], id: 'call_list'),
        Reply::withText('V září jsi byl 7. 9. v Dejvické u Adama Nováka na kotli.'),
    ]);
    [$search, $list] = recordToolsResults($model);
    $found = recordToolsBody($search['text']);

    expect($search['error'])->toBeFalse()
        ->and(json_decode($search['text'], true)['source'])->toBe(SearchRecordsTool::NAME)
        ->and($found['items'][0])->toMatchArray(['address' => "jobs/{$adam->jobId}", 'kind' => 'jobs', 'title' => 'Kotel Dejvice', 'subtitle' => 'Adam Novák, Dejvická 5, Praha'])
        ->and(array_column($found['items'], 'address'))->toBe(["jobs/{$adam->jobId}", "visits/{$visit}"])
        ->and($found['counts'])->toBe(['jobs' => 1, 'visits' => 1])
        // Lidé období nemají: druh se přeskočí a výsledek to řekne, bez filtru by vrátil všechny Nováky.
        ->and(array_keys($found['skipped']))->toBe(['people'])
        ->and($found['skipped']['people'])->toContain('from, to')
        ->and($list['error'])->toBeFalse()
        ->and(array_column(recordToolsBody($list['text'])['items'], 'address'))->toBe(["visits/{$visit}"])
        // Výsledky čtení nejsou záznamy rozhovoru (#802): v historii je jen otázka a odpověď.
        ->and(array_column(TradesmanTurns::entries($scene), 0))->toBe(['text_user', 'text_assistant'])
        ->and(json_encode(TradesmanTurns::entries($scene), JSON_UNESCAPED_UNICODE))->toContain('V září jsi byl 7. 9.')->not->toContain("jobs/{$adam->jobId}");
});

it('„ten kotel, co tekl“: hledání dá adresy a get_record celý záznam s adresami zákazníka a návštěv', function () {
    ['scene' => $scene, 'customers' => [$adam], 'visits' => [$visit]] = recordToolsScene();

    $rows = recordToolsBody(recordToolsAsk($scene, SearchRecordsTool::NAME, ['query' => 'kotel', 'kinds' => ['jobs']])['text']);
    $read = recordToolsAsk($scene, GetRecordTool::NAME, ['address' => "jobs/{$adam->jobId}"]);

    expect(array_column($rows['items'], 'title'))->toEqualCanonicalizing(['Kotel Dejvice', 'Kotel Břevnov', 'Kotel Střešovice'])
        ->and(array_keys($rows))->toBe(['items', 'count'])
        ->and($read['error'])->toBeFalse()
        ->and(json_decode($read['text'], true)['source'])->toBe(GetRecordTool::NAME)
        ->and(recordToolsBody($read['text'])['record'])->toMatchArray([
            'address' => "jobs/{$adam->jobId}",
            'title' => 'Kotel Dejvice',
            'customer' => ['address' => "people/{$adam->customerId}", 'name' => 'Adam Novák'],
            'visits_count' => 1,
        ])
        ->and(recordToolsBody($read['text'])['record']['visits'][0]['address'])->toBe("visits/{$visit}");
});

it('„dva Novákové“: hledání lidí vrátí všechny shody s tím, čím se liší, a Bára se může doptat', function () {
    ['scene' => $scene, 'customers' => $customers] = recordToolsScene();

    $rows = recordToolsBody(recordToolsAsk($scene, SearchRecordsTool::NAME, ['query' => 'Novák', 'kinds' => ['people']])['text']);

    expect(array_column($rows['items'], 'title'))->toBe(['Adam Novák', 'Bedřich Novák', 'Cyril Novák'])
        ->and(array_column($rows['items'], 'address'))->toBe(array_map(fn (Appointments $customer) => "people/{$customer->customerId}", $customers))
        ->and(array_filter(array_column($rows['items'], 'subtitle')))->toHaveCount(3)
        ->and($rows['count'])->toBe(3);
});

it('hledání nad limit se ořízne: dvacet řádků, počet všech a rada zúžit; přesně limit bez rady', function () {
    $scene = Appointments::scene();
    foreach (range(1, SearchRecordsTool::LIMIT) as $i) {
        People::create($scene->company, "Petr Novák {$i}", sprintf('+4207775550%02d', $i));
    }
    $atLimit = recordToolsBody(recordToolsAsk($scene, SearchRecordsTool::NAME, ['query' => 'Novák', 'kinds' => ['people']])['text']);
    People::create($scene->company, 'Petr Novák 21', '+420777555021');
    People::create($scene->company, 'Petr Novák 22', '+420777555022');

    $over = recordToolsBody(recordToolsAsk($scene, SearchRecordsTool::NAME, ['query' => 'Novák', 'kinds' => ['people']])['text']);

    expect($atLimit['items'])->toHaveCount(SearchRecordsTool::LIMIT)
        ->and($atLimit)->not->toHaveKey('more')
        ->and($over['items'])->toHaveCount(SearchRecordsTool::LIMIT)
        ->and($over['count'])->toBe(22)
        ->and($over['more'])->toStartWith('Dalších záznamů: 2.')->toContain('zúž dotaz')
        ->and($over)->not->toHaveKey('next_cursor');
});

it('hledání napříč druhy rozdá limit všem druhům, žádný druh nezakryje ostatní', function () {
    ['scene' => $scene] = recordToolsScene();

    $rows = recordToolsBody(recordToolsAsk($scene, SearchRecordsTool::NAME, ['query' => 'Novák', 'kinds' => ['people', 'visits'], 'limit' => 4])['text']);

    expect(array_count_values(array_column($rows['items'], 'kind')))->toBe(['people' => 2, 'visits' => 2])
        ->and($rows['counts'])->toBe(['people' => 3, 'visits' => 3])
        ->and($rows['count'])->toBe(6)
        ->and($rows['more'])->toStartWith('Dalších záznamů: 2.');
});

it('nic nenajde: prázdný výsledek s nápovědou, co zkusit, ne chyba', function (string $tool, array $input) {
    ['scene' => $scene] = recordToolsScene();

    $result = recordToolsAsk($scene, $tool, $input);

    expect($result['error'])->toBeFalse()
        ->and(recordToolsBody($result['text'])['items'])->toBe([])
        ->and(recordToolsBody($result['text'])['hint'])->toStartWith('Nic takového v šuplíku není.')->toContain('jiný druh');
})->with([
    'hledání' => [SearchRecordsTool::NAME, ['query' => 'xyzzy']],
    'výpis' => [ListRecordsTool::NAME, ['kind' => 'jobs', 'filters' => ['from' => '2027-01-01']]],
]);

it('filtr, který nemá žádný z hledaných druhů: nehledalo se nikde a výsledek to řekne, ne „v šuplíku nic není“', function () {
    ['scene' => $scene] = recordToolsScene();

    $result = recordToolsAsk($scene, SearchRecordsTool::NAME, ['query' => 'Novák', 'kinds' => ['people'], 'from' => '2026-09-01']);
    $body = recordToolsBody($result['text']);

    expect($result['error'])->toBeFalse()
        ->and($body['items'])->toBe([])
        ->and($body['hint'])->toStartWith('Nikde se nehledalo')
        ->and(array_keys($body['skipped']))->toBe(['people']);
});

it('list_records stránkuje kurzorem bez duplicit a mezer', function () {
    ['scene' => $scene] = recordToolsScene();
    $addresses = [];
    $cursor = null;
    $pages = 0;

    do {
        $page = recordToolsBody(recordToolsAsk($scene, ListRecordsTool::NAME, ['kind' => 'jobs', 'sort' => 'oldest', 'limit' => 2, ...($cursor === null ? [] : ['cursor' => $cursor])])['text']);
        expect(count($page['items']))->toBeLessThanOrEqual(2)->and($page['count'])->toBe(4);
        $addresses = [...$addresses, ...array_column($page['items'], 'address')];
        $cursor = $page['next_cursor'] ?? null;
        expect(array_key_exists('more', $page))->toBe($cursor !== null);
    } while ($cursor !== null && ++$pages < 5);

    expect($pages)->toBe(1)
        ->and($addresses)->toHaveCount(4)
        ->and(array_unique($addresses))->toHaveCount(4);
});

it('list_records s filtrem mimo schéma druhu je chyba s povolenými poli a nic nevypíše', function () {
    ['scene' => $scene, 'customers' => [$adam]] = recordToolsScene();

    $result = recordToolsAsk($scene, ListRecordsTool::NAME, ['kind' => 'people', 'filters' => ['job_id' => $adam->jobId]]);
    $cursor = recordToolsAsk($scene, ListRecordsTool::NAME, ['kind' => 'people', 'cursor' => 'neni-kurzor']);

    expect($result['error'])->toBeTrue()
        ->and($result['text'])->toContain('Povolená pole: role.')->toContain('nic se nenačetlo')
        ->and($result['text'])->not->toContain('Novák')
        ->and($cursor['error'])->toBeTrue()
        ->and($cursor['text'])->toContain('Kurzor není z předchozí stránky');
});

it('get_record s adresou jiné firmy: takový záznam není, nic z firmy B; hledání a výpis ji také nevidí', function () {
    ['scene' => $a] = recordToolsScene();
    $b = recordToolsOtherCompany($a);

    foreach (["jobs/{$b->jobId}", "people/{$b->customerId}"] as $address) {
        $read = recordToolsAsk($a, GetRecordTool::NAME, ['address' => $address]);

        expect($read['error'])->toBeFalse()
            ->and(recordToolsBody($read['text']))->toBe(['record' => null, 'hint' => GetRecordTool::MISSING])
            ->and($read['text'])->not->toContain('Bubeneč')->not->toContain('Zdeněk');
    }

    $search = recordToolsAsk($a, SearchRecordsTool::NAME, ['query' => 'Bubeneč']);
    $list = recordToolsAsk($a, ListRecordsTool::NAME, ['kind' => 'jobs']);

    expect(recordToolsBody($search['text'])['items'])->toBe([])
        ->and(recordToolsBody($list['text'])['count'])->toBe(4)
        ->and($list['text'])->not->toContain('Bubeneč')
        // Firma B svůj záznam má: od firmy A ho dělí jen hranice firmy.
        ->and(Jobs::load($b->company, $b->jobId)->title)->toBe('Kotel Bubeneč');
});

it('adresa, která nemá tvar druh/uuid, je chyba s radou, ne prázdný záznam', function () {
    ['scene' => $scene] = recordToolsScene();

    $result = recordToolsAsk($scene, GetRecordTool::NAME, ['address' => 'Kotel Dejvice']);

    expect($result['error'])->toBeTrue()
        ->and($result['text'])->toContain('Adresa záznamu má tvar druh/uuid');
});

it('tah zákazníka ani hovor nástroje nemá: brána volání odmítne a nic se nenačte', function (string $tool, AssistantMode $mode) {
    ['scene' => $scene] = recordToolsScene();
    Turns::registerTestModules();
    Proposals::registerTestModules();
    if ($mode === AssistantMode::Phone) {
        PhoneTestMode::register();
    }
    $model = FakeModel::swap([Reply::withToolCall($tool, RECORD_TOOL_INPUTS[$tool], id: 'call_records'), Reply::withText('Zeptám se řemeslníka.')]);

    Turns::run($scene->company, HoldTurns::room($scene), $mode);
    $result = recordToolsResults($model)[0];

    expect(array_column(Turns::all($scene->company), 'mode'))->toBe([$mode->value])
        ->and(array_map(fn ($offered) => $offered->name, $model->prompts()[0]->tools))->not->toContain($tool)
        ->and($result['error'])->toBeTrue()
        ->and($result['text'])->toBe("Nástroj {$tool} tu nemáš. Pokračuj bez něj.")
        ->and(Turns::steps($scene->company))->toContain('gate_decision:reject')->not->toContain('gate_decision:execute');
})->with(array_keys(RECORD_TOOL_INPUTS))->with(['zákazník' => AssistantMode::Customer, 'hovor' => AssistantMode::Phone]);

it('Hlídač nástroje má: brána je pustí a čtou jen ve vlastní firmě', function () {
    ['scene' => $a, 'customers' => [$adam]] = recordToolsScene();
    $b = recordToolsOtherCompany($a);
    // Tah Hlídače zatím nejde spustit (TODO(#224), režim nemá zdroje vstupů): volání jde přes
    // bránu a rovnou do nástroje za aktéra, kterého dává režim.
    $turn = new AssistantTurn((string) Str::uuid7(), $a->company->id, AssistantMode::Watcher, CueSubject::COMPANY, $a->company->id, null, (string) Str::uuid7(), 'test-1', CarbonImmutable::now());
    $run = new ToolRun($turn, "turn:{$turn->id}:1:0", app(TurnModes::class)->of(AssistantMode::Watcher)->actor($turn));
    $call = fn (string $tool, array $input): array => recordToolsBody(app(TurnTools::class)->get($tool)->run(new ToolCall('call_watcher', $tool, json_encode($input, JSON_THROW_ON_ERROR)), $run)->text);

    foreach (RECORD_TOOL_INPUTS as $tool => $input) {
        $verdict = CompanyContext::run($a->company->id, fn () => app(ToolGate::class)->decide(new ToolCall('call_watcher', $tool, json_encode($input, JSON_THROW_ON_ERROR)), $turn));

        expect($verdict->decision)->toBe(Verdict::Execute->value, $tool);
    }

    expect(array_column($call(SearchRecordsTool::NAME, ['query' => 'Novák', 'kinds' => ['people']])['items'], 'title'))->toBe(['Adam Novák', 'Bedřich Novák', 'Cyril Novák'])
        ->and($call(ListRecordsTool::NAME, ['kind' => 'jobs'])['count'])->toBe(4)
        ->and($call(GetRecordTool::NAME, ['address' => "jobs/{$adam->jobId}"])['record']['title'])->toBe('Kotel Dejvice')
        ->and($call(GetRecordTool::NAME, ['address' => "jobs/{$b->jobId}"]))->toBe(['record' => null, 'hint' => GetRecordTool::MISSING])
        ->and($call(SearchRecordsTool::NAME, ['query' => 'Bubeneč'])['items'])->toBe([])
        // TODO(#596): Hlídač za žádného uživatele nejedná, návštěvy proto zatím nevidí.
        ->and($call(ListRecordsTool::NAME, ['kind' => 'visits'])['items'])->toBe([]);
});

it('všechny tři jsou čtení, pro řemeslníka a Hlídače, a o zákazníkovi tahu nic netvrdí', function (string $tool) {
    $module = app(TurnTools::class)->get($tool);
    $turn = new AssistantTurn((string) Str::uuid7(), (string) Str::uuid7(), AssistantMode::Tradesman, CueSubject::COMPANY, (string) Str::uuid7(), null, (string) Str::uuid7(), 'test-1', CarbonImmutable::now());

    expect(ToolClasses::of($module))->toBe('read')
        ->and(array_map(fn (AssistantMode $mode) => $mode->value, $module->modes()))->toBe(['tradesman', 'watcher'])
        ->and($module->definition()->strict)->toBeFalse()
        ->and($module->person(new ToolCall('call_scope', $tool, json_encode(['person_id' => (string) Str::uuid7()], JSON_THROW_ON_ERROR)), $turn))->toBeNull();
})->with(array_keys(RECORD_TOOL_INPUTS));
