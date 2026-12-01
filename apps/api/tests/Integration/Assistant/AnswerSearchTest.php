<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Ai\StopReason;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\Internal\TurnRounds;
use App\Domain\Assistant\Tools\AnswerSearch\AnswerSearchTool;
use App\Domain\Assistant\Tools\GetRecord\GetRecordTool;
use App\Domain\Assistant\Tools\ListRecords\ListRecordsTool;
use App\Domain\Assistant\Tools\SearchRecords\SearchRecordsTool;
use App\Domain\Assistant\TurnFailed;
use App\Domain\Drawer\Searches\DrawerSearchState;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\DrawerSearches;
use Tests\Support\Assistant\RecordTools;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Memories;

/*
 * Odpověď na hledání v šuplíku nástrojem `answer_search` (#845): Bára řekne jednu větu a pod ni dá
 * záznamy, ze kterých ji má. Větu píše celou sama (zakladatel 10. 11. 2026: „Model napíše celou
 * větu“, #946), kód hlídá jen záznamy pod ní (pevná hranice: co se v Šuplíku ukáže): adresa,
 * kterou registr nepřečte, je chyba, kterou Bára opraví, a nic se neuloží.
 */

uses(CleanDatabase::class);

/**
 * Volání `answer_search` s větou a adresami záznamů pod ní.
 *
 * @param  list<mixed>  $refs
 */
function answerSearchCall(string $text, array $refs, string $before = '', string $id = 'call_answer'): Reply
{
    return Reply::withToolCall(AnswerSearchTool::NAME, ['text' => $text, 'refs' => $refs], text: $before, id: $id);
}

/** Záznamy z přípravy testu pod větou oznámí slepému fake; `$reason` říká, o které jde a který krok test vynechává. */
function answerSearchKnown(string $reason, string ...$ids): void
{
    foreach ($ids as $id) {
        BlindFake::knows($id, $reason);
    }
}

it('kdy jsem byl naposledy u Nováka: Bára hledá, vypíše návštěvy a odpoví celou větou; řemeslník ji dostane, jak ji napsala, a oba záznamy pod ní', function () {
    ['scene' => $scene, 'customers' => [$adam], 'visits' => [$visit]] = RecordTools::scene();
    $id = DrawerSearches::ask($scene, 'Kdy jsem byl naposledy u Adama Nováka?');
    // Člověka i návštěvu má Bára z výsledků tohoto tahu; zakázku by vzala ze čtení člověka, test ten krok vynechává.
    BlindFake::knows($adam->jobId, 'zakázka z přípravy testu; Bára ji má ze čtení člověka, test ten krok vynechává');

    $model = FakeModel::swap([
        Reply::withToolCall(SearchRecordsTool::NAME, ['query' => 'Adam Novák', 'kinds' => ['people']], text: 'Kouknu se do lidí.', id: 'call_search'),
        Reply::withToolCall(ListRecordsTool::NAME, ['kind' => 'visits', 'filters' => ['job_id' => $adam->jobId]], id: 'call_list'),
        answerSearchCall('Naposledy jsi byl u Nováka 7. 9.', ["people/{$adam->customerId}", "visits/{$visit}"], 'Mám to.'),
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

it('prázdná věta je chyba s návodem a nic se neuloží; opravená odpověď projde', function () {
    ['scene' => $scene, 'visits' => [$visit]] = RecordTools::scene();
    $id = DrawerSearches::ask($scene, 'Kdy jsem byl naposledy u Nováka?');
    $states = [];
    answerSearchKnown('návštěva z přípravy testu: Bára ji má z list_records v témže tahu, test hlídá prázdnou větu a opravu', $visit);

    $model = FakeModel::swap([
        answerSearchCall('  ', ["visits/{$visit}"]),
        function () use (&$states, $scene, $id, $visit): Reply {
            $states[] = [DrawerSearches::of($scene, $id)->state, DrawerSearches::of($scene, $id)->answer];

            return answerSearchCall('Naposledy 7. 9.', ["visits/{$visit}"], id: 'call_fixed');
        },
    ]);
    DrawerSearches::runTurn($scene);

    [$refused] = RecordTools::results($model);

    expect($refused['error'])->toBeTrue()
        ->and($refused['text'])->toContain('Věta je prázdná')->toContain('nic se neuložilo')
        ->and($states)->toBe([[DrawerSearchState::Searching, null]])
        ->and(DrawerSearches::of($scene, $id)->answer['sentence'])->toBe('Naposledy 7. 9.')
        ->and(array_column(DrawerSearches::of($scene, $id)->answer['records'], 'address'))->toBe(["visits/{$visit}"]);
});

it('vstup mimo schéma odmítne už brána a nic se neuloží: dlouhá věta, moc záznamů ani adresa, která není text, neprojdou', function (Closure $broken, string $guide) {
    ['scene' => $scene, 'customers' => [$adam], 'visits' => [$visit]] = RecordTools::scene();
    $id = DrawerSearches::ask($scene, 'Kdy jsem byl naposledy u Nováka?');
    answerSearchKnown('návštěva z přípravy testu: Bára ji má z list_records v témže tahu, test hlídá vstup, který brána odmítne', $visit);
    $model = FakeModel::swap([answerSearchCall(...$broken($adam, $visit)), answerSearchCall('V šuplíku nic takového není.', [], id: 'call_fixed')]);

    DrawerSearches::runTurn($scene);

    [$refused] = RecordTools::results($model);

    expect($refused['error'])->toBeTrue()
        ->and($refused['text'])->toContain('Vstup nástroje neodpovídá schématu, nic se neprovedlo.')->toContain($guide)
        ->and(DrawerSearches::of($scene, $id)->answer)->toEqual(['sentence' => 'V šuplíku nic takového není.', 'records' => []]);
})->with([
    'věta delší, než schéma dovolí' => [fn (Appointments $adam, string $visit) => [str_repeat('á', 601), []], '/text'],
    'víc záznamů, než schéma dovolí' => [fn (Appointments $adam, string $visit) => ['Byl jsi tam 7. 9.', array_fill(0, 21, "visits/{$visit}")], '/refs'],
    'adresa, která není text' => [fn (Appointments $adam, string $visit) => ['Byl jsi tam 7. 9.', [['address' => "visits/{$visit}"]]], '/refs/0'],
]);

it('adresa, kterou registr nepřečte, je chyba s návodem: z cizí firmy se do odpovědi nedostane nic', function (Closure $address, string $guide) {
    ['scene' => $scene, 'visits' => [$visit]] = RecordTools::scene();
    [$b, $foreignVisit] = RecordTools::otherCompany($scene);
    $id = DrawerSearches::ask($scene, 'Kdy jsem byl naposledy u Nováka?');
    $refusedAddress = $address($b, $foreignVisit);
    if (str_contains($refusedAddress, '/')) {
        BlindFake::knows(explode('/', $refusedAddress)[1], 'schválně adresa, kterou registr nepřečte: test hlídá, že se do odpovědi nedostane');
    }
    answerSearchKnown('návštěva z přípravy testu: Bára ji má z list_records v témže tahu, test hlídá opravu po cizí adrese', $visit);

    $model = FakeModel::swap([
        answerSearchCall('Byl jsi tam 7. 9.', [$refusedAddress]),
        answerSearchCall('Byl jsi tam 7. 9.', ["visits/{$visit}"], id: 'call_fixed'),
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
    'neznámý druh' => [fn (Appointments $b, string $visit) => 'warranties/'.Str::uuid7(), 'Druh záznamu warranties neexistuje'],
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

it('dva Novákové: Bára se větou zeptá, kterého myslí, a oba jsou pod ní; rozhodnutí kartou režim nemá', function () {
    ['scene' => $scene, 'customers' => [$adam, $bedrich]] = RecordTools::scene();
    $id = DrawerSearches::ask($scene, 'Kdy jsem byl naposledy u Nováka?');
    $model = FakeModel::swap([
        Reply::withToolCall(SearchRecordsTool::NAME, ['query' => 'Novák', 'kinds' => ['people']], text: 'Kouknu se do lidí.', id: 'call_search'),
        answerSearchCall('Který z nich: Adam Novák, nebo Bedřich Novák?', ["people/{$adam->customerId}", "people/{$bedrich->customerId}"]),
    ]);

    DrawerSearches::runTurn($scene);

    $answer = DrawerSearches::of($scene, $id)->answer;

    expect($answer['sentence'])->toBe('Který z nich: Adam Novák, nebo Bedřich Novák?')
        ->and(array_column($answer['records'], 'title'))->toBe(['Adam Novák', 'Bedřich Novák'])
        ->and(array_map(fn ($tool) => $tool->name, $model->prompts()[0]->tools))->not->toContain('ask_for_decision')
        ->and(Turns::handoffs($scene->company))->toBe([]);
});

it('pod větou může být každý druh záznamu: člověk, zakázka, návštěva i paměť', function () {
    ['scene' => $scene, 'customers' => [$adam], 'visits' => [$visit]] = RecordTools::scene();
    $memory = Memories::id(Memories::remember($scene->company, 'Zvonit dvakrát.', 'person', $adam->customerId));
    $id = DrawerSearches::ask($scene, 'Co mám u Adama Nováka?');
    answerSearchKnown('člověk, zakázka, návštěva a paměť z přípravy testu: test hlídá, že pod větou může být každý druh, čtení vynechává', $adam->customerId, $adam->jobId, $visit, $memory);
    FakeModel::swap([answerSearchCall('U Nováka máš Kotel Dejvice, byl jsi tam 7. 9., a máš zvonit dvakrát.', ["people/{$adam->customerId}", "jobs/{$adam->jobId}", "visits/{$visit}", "memories/{$memory}"])]);

    DrawerSearches::runTurn($scene);

    $answer = DrawerSearches::of($scene, $id)->answer;

    expect($answer['sentence'])->toBe('U Nováka máš Kotel Dejvice, byl jsi tam 7. 9., a máš zvonit dvakrát.')
        ->and(array_column($answer['records'], 'kind'))->toBe(['people', 'jobs', 'visits', 'memories']);
});

it('stejná adresa v refs dvakrát je pod větou jednou', function () {
    ['scene' => $scene, 'customers' => [$adam]] = RecordTools::scene();
    $id = DrawerSearches::ask($scene, 'Co mám s Novákem?');
    answerSearchKnown('člověk z přípravy testu: test hlídá jednu adresu dvakrát v refs, hledání vynechává', $adam->customerId);
    $address = "people/{$adam->customerId}";
    FakeModel::swap([answerSearchCall('S Novákem nic nemáš, Novákovi jsi nevolal.', [$address, $address])]);

    DrawerSearches::runTurn($scene);

    $answer = DrawerSearches::of($scene, $id)->answer;

    expect($answer['sentence'])->toBe('S Novákem nic nemáš, Novákovi jsi nevolal.')
        ->and(array_column($answer['records'], 'address'))->toBe([$address]);
});

it('třetí neúspěšná odpověď tah ukončí: řemeslník dostane větu zálohy, ne to, co Bára napsala před nástrojem', function () {
    ['scene' => $scene] = RecordTools::scene();
    $id = DrawerSearches::ask($scene, 'Kdy jsem byl naposledy u Nováka?');
    $model = FakeModel::swap([
        ...array_map(fn (int $try) => answerSearchCall('Byl jsi tam 7. 9.', ['Novák'], 'Mám to.', "call_{$try}"), range(1, 3)),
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
    answerSearchKnown('návštěva z přípravy testu: test hlídá hranu schématu, list_records vynechává', $visit);
    FakeModel::swap([answerSearchCall(str_repeat('á', 600), array_fill(0, 20, "visits/{$visit}"))]);

    DrawerSearches::runTurn($scene);

    expect(DrawerSearches::of($scene, $id)->state)->toBe(DrawerSearchState::Done)
        ->and(DrawerSearches::of($scene, $id)->answer['sentence'])->toBe(str_repeat('á', 600))
        ->and(array_column(DrawerSearches::of($scene, $id)->answer['records'], 'address'))->toBe(["visits/{$visit}"]);
});

it('pád po třetím neúspěšném podání: obnovený tah ho přehraje jako poslední, další pokus Bára nedostane a model se už nevolá', function () {
    ['scene' => $scene] = RecordTools::scene();
    $id = DrawerSearches::ask($scene, 'Kdy jsem byl naposledy u Nováka?');
    $model = FakeModel::swap([
        ...array_map(fn (int $try) => answerSearchCall('Byl jsi tam 7. 9.', ['Novák'], id: "call_{$try}"), range(1, 3)),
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

it('odpověď v posledním kole pojistky ještě projde: po 24 čteních Bára odpoví', function () {
    ['scene' => $scene, 'customers' => [$adam]] = RecordTools::scene();
    $id = DrawerSearches::ask($scene, 'Co všechno mám o Novákovi?');
    $address = "people/{$adam->customerId}";
    // Test vyčerpá kola čtením: Adama by Bára měla z hledání, ostatní adresy jsou schválně výplň, kterou nic nenajde.
    BlindFake::knows($adam->customerId, 'člověk z přípravy testu; test hlídá jen poslední kolo pojistky, hledání vynechává');
    foreach (range(2, TurnRounds::LIMIT - 1) as $call) {
        BlindFake::knows(explode('/', RecordTools::unknownAddress($call))[1], 'výplň kol: schválně adresa, která nikoho neurčuje');
    }
    FakeModel::swap([
        ...array_map(fn (int $call) => Reply::withToolCall(GetRecordTool::NAME, ['address' => $call === 1 ? $address : RecordTools::unknownAddress($call)], id: "call_{$call}"), range(1, TurnRounds::LIMIT - 1)),
        answerSearchCall('Máš tu Nováka.', [$address]),
    ]);

    DrawerSearches::runTurn($scene);

    expect(DrawerSearches::of($scene, $id)->state)->toBe(DrawerSearchState::Done)
        ->and(DrawerSearches::of($scene, $id)->answer['sentence'])->toBe('Máš tu Nováka.');
});

it('pád mezi uložením odpovědi a zápisem výsledku: obnovený tah podání přehraje, odpověď zůstane a model se už nevolá', function () {
    ['scene' => $scene, 'visits' => [$visit]] = RecordTools::scene();
    $id = DrawerSearches::ask($scene, 'Kdy jsem byl naposledy u Nováka?');
    answerSearchKnown('návštěva z přípravy testu: test hlídá obnovený tah po uložené odpovědi, list_records vynechává', $visit);
    $model = FakeModel::swap([answerSearchCall('Naposledy 7. 9.', ["visits/{$visit}"]), Reply::withText('Tohle se už nezavolá.')]);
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
    $bad = fn (int $try) => answerSearchCall('Naposledy 7. 9.', ['Novák'], id: "call_{$try}");
    answerSearchKnown('návštěva z přípravy testu: test hlídá opravu po dvou neúspěšných podáních, list_records vynechává', $visit);
    FakeModel::swap([$bad(1), $bad(2), fn () => throw new RuntimeException('model spadl'), answerSearchCall('Naposledy 7. 9.', ["visits/{$visit}"], id: 'call_fixed')]);

    expect(fn () => DrawerSearches::runTurn($scene))->toThrow(TurnFailed::class);
    DrawerSearches::runTurn($scene);

    expect(DrawerSearches::of($scene, $id)->state)->toBe(DrawerSearchState::Done)
        ->and(DrawerSearches::of($scene, $id)->answer['sentence'] ?? null)->toBe('Naposledy 7. 9.');
});

it('dvě odpovědi naráz: platí první, druhá ji nepřepíše', function () {
    ['scene' => $scene, 'visits' => [$first, $second]] = RecordTools::scene();
    $id = DrawerSearches::ask($scene, 'Kdy jsem byl naposledy u Nováka?');
    answerSearchKnown('návštěvy z přípravy testu: test hlídá dvě odpovědi naráz, list_records vynechává', $first, $second);
    $call = fn (string $callId, string $visit) => new ToolCall($callId, AnswerSearchTool::NAME, json_encode(['text' => 'Naposledy 7. 9.', 'refs' => ["visits/{$visit}"]], JSON_THROW_ON_ERROR));
    FakeModel::swap([new Reply([$call('call_a', $first), $call('call_b', $second)], StopReason::ToolCall)]);

    DrawerSearches::runTurn($scene);

    expect(DrawerSearches::of($scene, $id)->answer['sentence'] ?? null)->toBe('Naposledy 7. 9.')
        ->and(array_column(DrawerSearches::of($scene, $id)->answer['records'] ?? [], 'address'))->toBe(["visits/{$first}"]);
});
