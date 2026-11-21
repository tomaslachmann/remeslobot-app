<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Internal\ToolCalls;
use App\Domain\Assistant\RepeatedCalls\RepeatedCallGuard;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\Assistant\LookupTool;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTestMode;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Rooms;

/*
 * Detekce opakovaného volání (#1275), šev 3 s fake modelem: třetí stejné volání téhož nástroje se stejným vstupem
 * a stejným výsledkem v jednom tahu brána odmítne a model dostane větu, že opakování nic nového nepřinese. Jiný vstup
 * nebo jiný výsledek projde. Režim je testovací, strop volání 8 (jedna odpověď modelu = jedno volání).
 */

uses(CleanDatabase::class);

beforeEach(fn () => Turns::registerTestModules());

/** @return array{list<string>, list<array{string, bool}>} kroky tahu a výsledky nástrojů, které model naposledy viděl */
function repeatedTurn(array $replies): array
{
    $a = Companies::create('Hájek instalatérství');
    $room = (string) Rooms::hiddenCall($a, 'call-1', 'Vzkaz: ozvěte se.')->roomId;
    $model = FakeModel::swap([...$replies, Reply::withText('Hotovo.')]);

    Turns::run($a, $room, AssistantMode::Tradesman);

    // Za výsledkem je u každého výsledku věta o zbývajících voláních; porovnává se jen text nástroje.
    return [Turns::steps($a), array_map(fn (array $result) => [explode("\n\n", $result[0])[0], $result[1]], ReplyTurns::results($model))];
}

/** @param array<string, mixed> $input */
function repeatLookup(string $id, array $input = []): Reply
{
    return Reply::withToolCall('lookup', $input, id: $id);
}

it('třetí stejné volání se stejným vstupem a výsledkem brána odmítne; model dostane větu, nástroj se neprovede', function () {
    [$steps, $results] = repeatedTurn([repeatLookup('call_1'), repeatLookup('call_2'), repeatLookup('call_3')]);

    expect(LookupTool::$runs)->toHaveCount(2)
        ->and($steps)->toBe(['model_reply', 'gate_decision:execute', 'tool_result', 'model_reply', 'gate_decision:execute', 'tool_result', 'model_reply', 'gate_decision:reject', 'tool_result', 'model_reply'])
        ->and($results)->toBe([['Stav: vše v pořádku.', false], ['Stav: vše v pořádku.', false], [RepeatedCallGuard::REFUSAL, true]]);
});

it('stejný vstup v jiném pořadí klíčů je stejný vstup', function () {
    [, $results] = repeatedTurn([repeatLookup('call_1', ['a' => 1, 'b' => ['x' => 1, 'y' => 2]]), repeatLookup('call_2', ['b' => ['y' => 2, 'x' => 1], 'a' => 1]), repeatLookup('call_3', ['b' => ['x' => 1, 'y' => 2], 'a' => 1])]);

    expect(LookupTool::$runs)->toHaveCount(2)
        ->and($results[2])->toBe([RepeatedCallGuard::REFUSAL, true]);
});

it('jiný vstup projde: tři volání téhož nástroje s různým vstupem se provedou', function () {
    [, $results] = repeatedTurn([repeatLookup('call_1', ['n' => 1]), repeatLookup('call_2', ['n' => 2]), repeatLookup('call_3', ['n' => 3])]);

    expect(LookupTool::$runs)->toHaveCount(3)
        ->and(array_column($results, 1))->toBe([false, false, false]);
});

it('jiný výsledek projde: stejný vstup potřetí se provede, když se výsledek mezi voláními změnil', function () {
    LookupTool::$texts = ['Stav: A.', 'Stav: B.', 'Stav: B.'];

    [, $results] = repeatedTurn([repeatLookup('call_1'), repeatLookup('call_2'), repeatLookup('call_3'), repeatLookup('call_4')]);

    // Třetí volání se provede, protože dvě předchozí výsledkem nesouhlasily; čtvrté je odmítnuté: dvě poslední souhlasí.
    expect(LookupTool::$runs)->toHaveCount(3)
        ->and($results)->toBe([['Stav: A.', false], ['Stav: B.', false], ['Stav: B.', false], [RepeatedCallGuard::REFUSAL, true]]);
});

it('mezi stejnými voláními smí být jiná volání: opakování se počítá podle vstupu, ne podle sousedství', function () {
    [, $results] = repeatedTurn([repeatLookup('call_1'), repeatLookup('call_2', ['n' => 1]), repeatLookup('call_3'), repeatLookup('call_4', ['n' => 1]), repeatLookup('call_5')]);

    expect(LookupTool::$runs)->toHaveCount(4)
        ->and($results[4])->toBe([RepeatedCallGuard::REFUSAL, true]);
});

it('po odmítnutí zůstane odmítnuto: čtvrté a páté stejné volání brána odmítne taky, nástroj neproběhne', function () {
    [, $results] = repeatedTurn([repeatLookup('call_1'), repeatLookup('call_2'), repeatLookup('call_3'), repeatLookup('call_4'), repeatLookup('call_5')]);

    expect(LookupTool::$runs)->toHaveCount(2)
        ->and(array_column($results, 1))->toBe([false, false, true, true, true])
        ->and(array_slice(array_column($results, 0), 2))->toBe([RepeatedCallGuard::REFUSAL, RepeatedCallGuard::REFUSAL, RepeatedCallGuard::REFUSAL]);
});

it('strop volání má přednost před opakováním: stejné volání nad stropem dostane větu o stropu', function () {
    // S nástrojem na odpověď tah po stropu pokračuje, jedno volání nad strop brána odmítne.
    TradesmanTestMode::$limit = 2;
    TradesmanTestMode::$answerTool = 'answer_unused';
    $a = Companies::create('Hájek instalatérství');
    $room = (string) Rooms::hiddenCall($a, 'call-1', 'Vzkaz: ozvěte se.')->roomId;
    FakeModel::swap([repeatLookup('call_1'), repeatLookup('call_2'), repeatLookup('call_3'), Reply::withText('Hotovo.')]);

    Turns::run($a, $room, AssistantMode::Tradesman);
    $reason = CompanyContext::run($a->id, fn () => DB::table('assistant_turn_steps')->where('kind', 'gate_decision')->where('tool_call_id', 'call_3')->value('gate_reason'));

    expect(LookupTool::$runs)->toHaveCount(2)
        ->and($reason)->toBe(ToolCalls::OVER_LIMIT);
});

it('otisky vstupu a výsledku žijí jen po dobu tahu: po jeho konci kroky žádný nenesou', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = (string) Rooms::hiddenCall($a, 'call-1', 'Vzkaz: ozvěte se.')->roomId;
    FakeModel::swap([repeatLookup('call_1'), repeatLookup('call_2'), repeatLookup('call_3'), Reply::withText('Hotovo.')]);

    Turns::run($a, $room, AssistantMode::Tradesman);

    expect(Turns::all($a)[0]->state)->toBe('done')
        ->and(CompanyContext::run($a->id, fn () => DB::table('assistant_turn_steps')->whereNotNull('input_hash')->orWhereNotNull('result_hash')->count()))->toBe(0);
});
