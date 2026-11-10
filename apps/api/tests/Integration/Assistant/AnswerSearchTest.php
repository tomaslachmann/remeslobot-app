<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Ai\StopReason;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Assistant\Tools\AnswerSearch\AnswerSearchTool;
use App\Domain\Assistant\Tools\GetRecord\GetRecordTool;
use App\Domain\Assistant\Tools\ListRecords\ListRecordsTool;
use App\Domain\Assistant\Tools\SearchRecords\SearchRecordsTool;
use App\Domain\Assistant\TurnFailed;
use App\Domain\Drawer\Searches\DrawerSearchState;
use App\Domain\People\Actions\RecordPersonNameForms;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\DrawerSearches;
use Tests\Support\Assistant\RecordTools;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Memories;
use Tests\Support\People;

/*
 * Odpověď na hledání v šuplíku nástrojem `answer_search` (#845): Bára řekne jednu větu a pod ni dá
 * záznamy, ze kterých ji má; jména a data do věty dosadí kód ze záznamů. Tabulka testů schválená
 * zakladatelem 9. 11. 2026 (pevná hranice: co se v Šuplíku ukáže): místo bez adresy, adresa bez
 * místa a adresa, kterou registr nepřečte, jsou chyba, kterou Bára opraví, a nic se neuloží.
 * Větu s číslem nebo datem psaným Bárou zkouší #846.
 */

uses(CleanDatabase::class);

/** Volání `answer_search` s větou a záznamy pod ní. */
function answerSearchCall(string $text, array $refs, string $before = '', string $id = 'call_answer'): Reply
{
    return Reply::withToolCall(AnswerSearchTool::NAME, ['text' => $text, 'refs' => $refs], text: $before, id: $id);
}

/** Zákazník scény dostane krátké jméno Novák a jeho tvary, jak je Bára zapisuje (#458). */
function answerSearchNamed(Appointments $customer): void
{
    People::run($customer->company, new RecordPersonNameForms($customer->customerId, ['short_name' => 'Novák', 'initial' => 'N', 'genitive' => 'Nováka', 'dative' => 'Novákovi', 'accusative' => 'Nováka', 'instrumental' => 'Novákem']));
}

it('kdy jsem byl naposledy u Nováka: Bára hledá, vypíše návštěvy a odpoví větou se jménem v pádě a datem ze záznamů; oba jsou pod ní', function () {
    ['scene' => $scene, 'customers' => [$adam], 'visits' => [$visit]] = RecordTools::scene();
    answerSearchNamed($adam);
    $id = DrawerSearches::ask($scene, 'Kdy jsem byl naposledy u Adama Nováka?');

    $model = FakeModel::swap([
        Reply::withToolCall(SearchRecordsTool::NAME, ['query' => 'Adam Novák', 'kinds' => ['people']], text: 'Kouknu se do lidí.', id: 'call_search'),
        Reply::withToolCall(ListRecordsTool::NAME, ['kind' => 'visits', 'filters' => ['job_id' => $adam->jobId]], id: 'call_list'),
        answerSearchCall('Naposledy jsi byl u {ref:1} {ref:2}.', [['address' => "people/{$adam->customerId}", 'case' => 'genitive'], ['address' => "visits/{$visit}"]], 'Mám to.'),
    ]);
    DrawerSearches::runTurn($scene);

    $search = DrawerSearches::of($scene, $id);

    expect($model->remaining())->toBe(0)
        ->and(array_column(RecordTools::results($model), 'error'))->toBe([false, false])
        ->and($search->state)->toBe(DrawerSearchState::Done)
        ->and($search->answer['sentence'])->toBe('Naposledy jsi byl u Nováka 7. 9.')
        ->and($search->answer['records'])->toEqual([
            ['address' => "people/{$adam->customerId}", 'kind' => 'people', 'title' => 'Adam Novák', 'subtitle' => '+420 777 000 001', 'date' => '2026-09-01T10:00:00+02:00'],
            ['address' => "visits/{$visit}", 'kind' => 'visits', 'title' => 'Kotel Dejvice', 'subtitle' => 'Adam Novák, Dejvická 5, Praha', 'date' => '2026-09-07T08:00:00+02:00'],
        ])
        ->and(Turns::all($scene->company)[0]->state)->toBe('done')
        ->and(Turns::handoffs($scene->company))->toBe([]);
});

it('porušený kontrakt míst je chyba s návodem a nic se neuloží; opravená odpověď projde', function (Closure $broken, string $guide) {
    ['scene' => $scene, 'customers' => [$adam], 'visits' => [$visit]] = RecordTools::scene();
    $id = DrawerSearches::ask($scene, 'Kdy jsem byl naposledy u Nováka?');
    $states = [];

    $model = FakeModel::swap([
        answerSearchCall(...$broken($adam, $visit)),
        function () use (&$states, $scene, $id, $visit): Reply {
            $states[] = [DrawerSearches::of($scene, $id)->state, DrawerSearches::of($scene, $id)->answer];

            return answerSearchCall('Naposledy {ref:1}.', [['address' => "visits/{$visit}"]], id: 'call_fixed');
        },
    ]);
    DrawerSearches::runTurn($scene);

    [$refused] = RecordTools::results($model);

    expect($refused['error'])->toBeTrue()
        ->and($refused['text'])->toContain($guide)->toContain('nic se neuložilo')
        ->and($states)->toBe([[DrawerSearchState::Searching, null]])
        ->and(DrawerSearches::of($scene, $id)->answer['sentence'])->toBe('Naposledy 7. 9.')
        ->and(array_column(DrawerSearches::of($scene, $id)->answer['records'], 'address'))->toBe(["visits/{$visit}"]);
})->with([
    'místo bez adresy' => [fn (Appointments $adam, string $visit) => ['Byl jsi tam {ref:1} a {ref:2}.', [['address' => "visits/{$visit}"]]], 'Místo {ref:2} nemá v refs adresu'],
    'adresa bez místa' => [fn (Appointments $adam, string $visit) => ['Byl jsi tam {ref:1}.', [['address' => "visits/{$visit}"], ['address' => "people/{$adam->customerId}"]]], 'Záznam 2 z refs nemá ve větě místo'],
    'místo jiného tvaru' => [fn (Appointments $adam, string $visit) => ['Byl jsi tam {ref:prvni}.', [['address' => "visits/{$visit}"]]], 'Zástupné místo má tvar {ref:n}'],
    'prázdná věta' => [fn (Appointments $adam, string $visit) => ['  ', []], 'Věta je prázdná'],
]);

it('vstup mimo schéma odmítne už brána a nic se neuloží: dlouhá věta, moc záznamů ani pád, který v datech není, neprojdou', function (Closure $broken, string $guide) {
    ['scene' => $scene, 'customers' => [$adam], 'visits' => [$visit]] = RecordTools::scene();
    $id = DrawerSearches::ask($scene, 'Kdy jsem byl naposledy u Nováka?');
    $model = FakeModel::swap([answerSearchCall(...$broken($adam, $visit)), answerSearchCall('V šuplíku nic takového není.', [], id: 'call_fixed')]);

    DrawerSearches::runTurn($scene);

    [$refused] = RecordTools::results($model);

    expect($refused['error'])->toBeTrue()
        ->and($refused['text'])->toContain('Vstup nástroje neodpovídá schématu, nic se neprovedlo.')->toContain($guide)
        ->and(DrawerSearches::of($scene, $id)->answer)->toEqual(['sentence' => 'V šuplíku nic takového není.', 'records' => []]);
})->with([
    'věta delší, než schéma dovolí' => [fn (Appointments $adam, string $visit) => [str_repeat('á', 601), []], '/text'],
    'víc záznamů, než schéma dovolí' => [fn (Appointments $adam, string $visit) => ['Byl jsi tam {ref:1}.', array_fill(0, 21, ['address' => "visits/{$visit}"])], '/refs'],
    'šestý pád' => [fn (Appointments $adam, string $visit) => ['Mluvili jste o {ref:1}.', [['address' => "people/{$adam->customerId}", 'case' => 'locative']]], '/refs/0/case'],
]);

it('adresa, kterou registr nepřečte, je chyba s návodem: z cizí firmy se do odpovědi nedostane nic', function (Closure $address, string $guide) {
    ['scene' => $scene, 'visits' => [$visit]] = RecordTools::scene();
    [$b, $foreignVisit] = RecordTools::otherCompany($scene);
    $id = DrawerSearches::ask($scene, 'Kdy jsem byl naposledy u Nováka?');

    $model = FakeModel::swap([
        answerSearchCall('Byl jsi tam {ref:1}.', [['address' => $address($b, $foreignVisit)]]),
        answerSearchCall('Byl jsi tam {ref:1}.', [['address' => "visits/{$visit}"]], id: 'call_fixed'),
    ]);
    DrawerSearches::runTurn($scene);

    [$refused] = RecordTools::results($model);
    $answer = DrawerSearches::of($scene, $id)->answer;

    expect($refused['error'])->toBeTrue()
        ->and($refused['text'])->toContain($guide)->not->toContain('Zdeněk')->not->toContain('Bubeneč')
        ->and($answer['sentence'])->toBe('Byl jsi tam 7. 9.')
        ->and(array_column($answer['records'], 'address'))->toBe(["visits/{$visit}"]);
})->with([
    'člověk cizí firmy' => [fn (Appointments $b, string $visit) => "people/{$b->customerId}", 'v šuplíku není, nic se neuložilo'],
    'návštěva v cizí firmě' => [fn (Appointments $b, string $visit) => "visits/{$visit}", 'v šuplíku není, nic se neuložilo'],
    'neznámý druh' => [fn (Appointments $b, string $visit) => 'invoices/'.Str::uuid7(), 'Druh záznamu invoices neexistuje'],
    'adresa jiného tvaru' => [fn (Appointments $b, string $visit) => 'Novák', 'Adresa záznamu má tvar druh/uuid'],
]);

it('když Bára nic nenajde, odpoví větou bez záznamů; okraje věty se neukládají', function () {
    ['scene' => $scene] = RecordTools::scene();
    $id = DrawerSearches::ask($scene, 'Kdy jsem byl u Dvořáků?');
    FakeModel::swap([
        Reply::withToolCall(SearchRecordsTool::NAME, ['query' => 'Dvořák'], text: 'Kouknu se do lidí.', id: 'call_search'),
        answerSearchCall("  V šuplíku nic takového není.\n", []),
    ]);

    DrawerSearches::runTurn($scene);

    expect(DrawerSearches::of($scene, $id)->state)->toBe(DrawerSearchState::Done)
        ->and(DrawerSearches::of($scene, $id)->answer)->toEqual(['sentence' => 'V šuplíku nic takového není.', 'records' => []]);
});

it('dva Novákové: řádky obou říkají Novák, věta se ale ptá, kterého myslí, celými jmény, a oba jsou pod ní; rozhodnutí kartou režim nemá', function () {
    ['scene' => $scene, 'customers' => [$adam, $bedrich]] = RecordTools::scene();
    answerSearchNamed($adam);
    answerSearchNamed($bedrich);
    $id = DrawerSearches::ask($scene, 'Kdy jsem byl naposledy u Nováka?');
    $model = FakeModel::swap([
        Reply::withToolCall(SearchRecordsTool::NAME, ['query' => 'Novák', 'kinds' => ['people']], text: 'Kouknu se do lidí.', id: 'call_search'),
        answerSearchCall('Který z nich: {ref:1}, nebo {ref:2}?', [['address' => "people/{$adam->customerId}"], ['address' => "people/{$bedrich->customerId}"]]),
    ]);

    DrawerSearches::runTurn($scene);

    $answer = DrawerSearches::of($scene, $id)->answer;

    $rows = array_column(RecordTools::body(RecordTools::results($model)[0]['text'])['items'], 'mention', 'title');

    // Co by dva lidé dali ve větě stejně, řemeslník by nerozeznal: dosadí se celá jména, jak je řádky nesou v title.
    expect($rows)->toMatchArray(['Adam Novák' => 'Novák', 'Bedřich Novák' => 'Novák'])
        ->and($answer['sentence'])->toBe('Který z nich: Adam Novák, nebo Bedřich Novák?')
        ->and(array_column($answer['records'], 'title'))->toBe(['Adam Novák', 'Bedřich Novák'])
        ->and(array_map(fn ($tool) => $tool->name, $model->prompts()[0]->tools))->not->toContain('ask_for_decision')
        ->and(Turns::handoffs($scene->company))->toBe([]);
});

it('paměť místo ve větě nemá: Bára ji řekne svými slovy a paměť je pod větou; s místem je to chyba', function () {
    ['scene' => $scene, 'customers' => [$adam]] = RecordTools::scene();
    answerSearchNamed($adam);
    $memory = Memories::id(Memories::remember($scene->company, 'Zvonit dvakrát.', 'person', $adam->customerId));
    $id = DrawerSearches::ask($scene, 'Co jsem si poznamenal k Novákovi?');
    $refs = [['address' => "people/{$adam->customerId}", 'case' => 'genitive'], ['address' => "memories/{$memory}"]];
    $model = FakeModel::swap([
        answerSearchCall('U {ref:1} platí {ref:2}', $refs),
        answerSearchCall('U {ref:1} máš zvonit dvakrát.', $refs, id: 'call_fixed'),
    ]);

    DrawerSearches::runTurn($scene);

    [$refused] = RecordTools::results($model);
    $answer = DrawerSearches::of($scene, $id)->answer;

    expect($refused['error'])->toBeTrue()
        ->and($refused['text'])->toContain('Záznam 2 z refs se do věty nedosazuje, jde jen pod ni')
        ->and($answer['sentence'])->toBe('U Nováka máš zvonit dvakrát.')
        ->and(array_column($answer['records'], 'title'))->toBe(['Adam Novák', 'Zvonit dvakrát.']);
});

it('řádek hledání a výpisu říká, co záznam do věty dosadí: člověk krátké jméno, zakázka název, návštěva datum, paměť nic; věta to pak řekne právě tak', function () {
    ['scene' => $scene, 'customers' => [$adam], 'visits' => [$visit]] = RecordTools::scene();
    answerSearchNamed($adam);
    $memory = Memories::id(Memories::remember($scene->company, 'Zvonit dvakrát.', 'person', $adam->customerId));
    $id = DrawerSearches::ask($scene, 'Co mám u Adama Nováka?');
    $addresses = ["people/{$adam->customerId}", "jobs/{$adam->jobId}", "visits/{$visit}", "memories/{$memory}"];

    $model = FakeModel::swap([
        Reply::withToolCall(SearchRecordsTool::NAME, ['query' => 'Adam Novák', 'kinds' => ['people']], id: 'call_people'),
        Reply::withToolCall(SearchRecordsTool::NAME, ['query' => 'Dejvice', 'kinds' => ['jobs']], id: 'call_jobs'),
        Reply::withToolCall(ListRecordsTool::NAME, ['kind' => 'visits', 'filters' => ['job_id' => $adam->jobId]], id: 'call_visits'),
        Reply::withToolCall(ListRecordsTool::NAME, ['kind' => 'memories'], id: 'call_memories'),
        answerSearchCall('U {ref:1} máš {ref:2}, byl jsi tam {ref:3}, a máš zvonit dvakrát.', [['address' => $addresses[0], 'case' => 'genitive'], ...array_map(fn (string $address) => ['address' => $address], array_slice($addresses, 1))]),
    ]);
    DrawerSearches::runTurn($scene);

    $rows = array_merge(...array_map(fn (array $result) => array_column(RecordTools::body($result['text'])['items'], null, 'address'), RecordTools::results($model)));

    expect(array_map(fn (string $address) => $rows[$address]['mention'] ?? null, $addresses))->toBe(['Novák', 'Kotel Dejvice', '7. 9.', null])
        ->and($rows[$addresses[3]])->not->toHaveKey('mention')
        ->and(DrawerSearches::of($scene, $id)->answer['sentence'])->toBe('U Nováka máš Kotel Dejvice, byl jsi tam 7. 9., a máš zvonit dvakrát.');
});

it('stejný člověk ve větě dvakrát v různých pádech je pod ní jednou', function () {
    ['scene' => $scene, 'customers' => [$adam]] = RecordTools::scene();
    answerSearchNamed($adam);
    $id = DrawerSearches::ask($scene, 'Co mám s Novákem?');
    $address = "people/{$adam->customerId}";
    FakeModel::swap([answerSearchCall('S {ref:1} nic nemáš, {ref:2} jsi nevolal.', [['address' => $address, 'case' => 'instrumental'], ['address' => $address, 'case' => 'dative']])]);

    DrawerSearches::runTurn($scene);

    $answer = DrawerSearches::of($scene, $id)->answer;

    expect($answer['sentence'])->toBe('S Novákem nic nemáš, Novákovi jsi nevolal.')
        ->and(array_column($answer['records'], 'address'))->toBe([$address]);
});

it('třetí neúspěšná odpověď tah ukončí: řemeslník dostane větu zálohy, ne to, co Bára napsala před nástrojem', function () {
    ['scene' => $scene] = RecordTools::scene();
    $id = DrawerSearches::ask($scene, 'Kdy jsem byl naposledy u Nováka?');
    $model = FakeModel::swap([
        ...array_map(fn (int $try) => answerSearchCall('Byl jsi tam {ref:1}.', [], 'Mám to.', "call_{$try}"), range(1, 3)),
        Reply::withText('Tohle už nikdo nečte.'),
    ]);

    DrawerSearches::runTurn($scene);

    $search = DrawerSearches::of($scene, $id);

    expect($model->remaining())->toBe(1)
        ->and($search->state)->toBe(DrawerSearchState::Failed)
        ->and($search->answer)->toEqual(['sentence' => DrawerSearches::FALLBACK, 'records' => []])
        ->and(Turns::handoffs($scene->company))->toBe([]);
});

it('věta i počet záznamů přesně na hraně schématu projdou', function () {
    ['scene' => $scene, 'visits' => [$visit]] = RecordTools::scene();
    $id = DrawerSearches::ask($scene, 'Kdy jsem byl naposledy u Nováka?');
    $places = implode(' ', array_map(fn (int $place) => "{ref:{$place}}", range(1, 20)));
    FakeModel::swap([answerSearchCall($places.' '.str_repeat('á', 599 - mb_strlen($places)), array_fill(0, 20, ['address' => "visits/{$visit}"]))]);

    DrawerSearches::runTurn($scene);

    expect(DrawerSearches::of($scene, $id)->state)->toBe(DrawerSearchState::Done)
        ->and(DrawerSearches::of($scene, $id)->answer['sentence'])->toStartWith('7. 9. 7. 9.')
        ->and(array_column(DrawerSearches::of($scene, $id)->answer['records'], 'address'))->toBe(["visits/{$visit}"]);
});

it('pád po třetím neúspěšném podání: obnovený tah ho přehraje jako poslední, další pokus Bára nedostane a model se už nevolá', function () {
    ['scene' => $scene] = RecordTools::scene();
    $id = DrawerSearches::ask($scene, 'Kdy jsem byl naposledy u Nováka?');
    $model = FakeModel::swap([
        ...array_map(fn (int $try) => answerSearchCall('Byl jsi tam {ref:1}.', [], id: "call_{$try}"), range(1, 3)),
        Reply::withText('Tohle už nikdo nečte.'),
    ]);
    Turns::breakTurnEnd();

    try {
        expect(fn () => DrawerSearches::runTurn($scene))->toThrow(TurnFailed::class);
    } finally {
        Turns::repairInserts();
    }
    DrawerSearches::runTurn($scene);

    expect($model->remaining())->toBe(1)
        ->and(DrawerSearches::of($scene, $id)->state)->toBe(DrawerSearchState::Failed)
        ->and(DrawerSearches::of($scene, $id)->answer)->toEqual(['sentence' => DrawerSearches::FALLBACK, 'records' => []])
        ->and(Turns::all($scene->company)[0]->state)->toBe('done');
});

it('odpověď se do stropu volání nepočítá: po posledním čtení má Bára pořád místo odpovědět', function () {
    ['scene' => $scene, 'customers' => [$adam]] = RecordTools::scene();
    answerSearchNamed($adam);
    $id = DrawerSearches::ask($scene, 'Co všechno mám o Novákovi?');
    $limit = app(TurnModes::class)->of(AssistantMode::DrawerSearch)->toolCallLimit();
    $address = "people/{$adam->customerId}";
    FakeModel::swap([
        ...array_map(fn (int $call) => Reply::withToolCall(GetRecordTool::NAME, ['address' => $address], id: "call_{$call}"), range(1, $limit)),
        answerSearchCall('Máš tu {ref:1}.', [['address' => $address, 'case' => 'accusative']]),
    ]);

    DrawerSearches::runTurn($scene);

    expect(DrawerSearches::of($scene, $id)->state)->toBe(DrawerSearchState::Done)
        ->and(DrawerSearches::of($scene, $id)->answer['sentence'])->toBe('Máš tu Nováka.');
});

it('závěrečný text se zástupným místem řemeslník nedostane: bez answer_search ho nemá kdo doplnit, přijde věta zálohy', function (string $text) {
    ['scene' => $scene] = RecordTools::scene();
    $id = DrawerSearches::ask($scene, 'Kdy jsem byl naposledy u Nováka?');
    FakeModel::swap([Reply::withText($text)]);

    DrawerSearches::runTurn($scene);

    expect(DrawerSearches::of($scene, $id)->state)->toBe(DrawerSearchState::Failed)
        ->and(DrawerSearches::of($scene, $id)->answer)->toEqual(['sentence' => DrawerSearches::FALLBACK, 'records' => []]);
})->with(['Naposledy jsi byl u {ref:1} {ref:2}.', 'Naposledy jsi tam byl {ref:1']);

it('pád mezi uložením odpovědi a zápisem výsledku: obnovený tah podání přehraje, odpověď zůstane a model se už nevolá', function () {
    ['scene' => $scene, 'visits' => [$visit]] = RecordTools::scene();
    $id = DrawerSearches::ask($scene, 'Kdy jsem byl naposledy u Nováka?');
    $model = FakeModel::swap([answerSearchCall('Naposledy {ref:1}.', [['address' => "visits/{$visit}"]]), Reply::withText('Tohle se už nezavolá.')]);
    Turns::breakInserts('assistant_turn_steps', 'tool_result');

    try {
        expect(fn () => DrawerSearches::runTurn($scene))->toThrow(TurnFailed::class);
        $saved = DrawerSearches::of($scene, $id)->answer;
    } finally {
        Turns::repairInserts();
    }
    DrawerSearches::runTurn($scene);

    expect($saved['sentence'] ?? null)->toBe('Naposledy 7. 9.')
        ->and(DrawerSearches::of($scene, $id)->answer)->toEqual($saved)
        ->and(DrawerSearches::of($scene, $id)->state)->toBe(DrawerSearchState::Done)
        ->and($model->remaining())->toBe(1)
        ->and(Turns::all($scene->company)[0]->state)->toBe('done');
});

it('obnovený tah za přehrané neúspěšné podání druhý pokus neplatí: Bára má pořád svůj poslední', function () {
    ['scene' => $scene, 'visits' => [$visit]] = RecordTools::scene();
    $id = DrawerSearches::ask($scene, 'Kdy jsem byl naposledy u Nováka?');
    $bad = fn (int $try) => answerSearchCall('Naposledy {ref:1}.', [], id: "call_{$try}");
    FakeModel::swap([$bad(1), $bad(2), fn () => throw new RuntimeException('model spadl'), answerSearchCall('Naposledy {ref:1}.', [['address' => "visits/{$visit}"]], id: 'call_fixed')]);

    expect(fn () => DrawerSearches::runTurn($scene))->toThrow(TurnFailed::class);
    DrawerSearches::runTurn($scene);

    expect(DrawerSearches::of($scene, $id)->state)->toBe(DrawerSearchState::Done)
        ->and(DrawerSearches::of($scene, $id)->answer['sentence'] ?? null)->toBe('Naposledy 7. 9.');
});

it('dvě odpovědi naráz: platí první, druhá ji nepřepíše', function () {
    ['scene' => $scene, 'visits' => [$first, $second]] = RecordTools::scene();
    $id = DrawerSearches::ask($scene, 'Kdy jsem byl naposledy u Nováka?');
    $call = fn (string $callId, string $visit) => new ToolCall($callId, AnswerSearchTool::NAME, json_encode(['text' => 'Naposledy {ref:1}.', 'refs' => [['address' => "visits/{$visit}"]]], JSON_THROW_ON_ERROR));
    FakeModel::swap([new Reply([$call('call_a', $first), $call('call_b', $second)], StopReason::ToolCall)]);

    DrawerSearches::runTurn($scene);

    expect(DrawerSearches::of($scene, $id)->answer['sentence'] ?? null)->toBe('Naposledy 7. 9.')
        ->and(array_column(DrawerSearches::of($scene, $id)->answer['records'] ?? [], 'address'))->toBe(["visits/{$first}"]);
});
