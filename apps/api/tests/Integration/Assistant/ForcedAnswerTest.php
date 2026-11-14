<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Ai\StopReason;
use App\Domain\Ai\Text;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolUse;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantServiceProvider;
use App\Domain\Assistant\FallbackReason;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\RecoverAssistantTurn;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Assistant\TurnEnd;
use App\Domain\Assistant\TurnFailed;
use App\Domain\Assistant\TurnFinish;
use App\Domain\Company\Company;
use App\Domain\Proposals\TurnKey;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Assistant\AnswerNoteTool;
use Tests\Support\Assistant\CountingGate;
use Tests\Support\Assistant\TradesmanTestMode;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Rooms;

/*
 * Vynucená odpověď (#1068, návrh §1.3): režim odpověď bez nástroje předat nemůže a chce ji podle
 * schématu nástroje na odpověď. Jádro udělá nejvýš jedno volání, ve kterém model nástroje volat nesmí,
 * se schématem odpovědi a JSON provede jako volání nástroje. Režim je registrovaný jen v testu, jádro
 * se podle režimu nevětví.
 * Tah zapisuje kroky a záznamy volání vlastním spojením, proto čistá databáze.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Turns::registerTestModules();
    app()->tag([AnswerNoteTool::class], AssistantServiceProvider::TOOLS);
    app()->forgetInstance(TurnTools::class);
    AnswerNoteTool::reset();
    TradesmanTestMode::$answerTool = AnswerNoteTool::NAME;
    TradesmanTestMode::$finishes = [TurnFinish::answer(FallbackReason::NoCustomerReply)];
});

/** Místnost s jedním vstupem pro testovací režim. */
function forcedRoom(Company $company): string
{
    return (string) Rooms::hiddenCall($company, 'call-1', 'Vzkaz: ozvěte se.')->roomId;
}

const FORCED_JSON = '{"text":"Ozvu se zítra."}';

it('text bez nástroje dostane jedno vynucené volání bez volání nástrojů se schématem odpovědi a JSON projde jako volání nástroje s klíčem kroku', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = forcedRoom($a);
    $model = FakeModel::swap([Reply::withText('Ozvu se zítra.'), Reply::withText(FORCED_JSON)]);

    Turns::run($a, $room, AssistantMode::Tradesman);
    [$turn] = Turns::all($a);
    [$first, $forced] = $model->prompts();
    $definition = app(TurnTools::class)->get(AnswerNoteTool::NAME)->definition();

    expect($model->remaining())->toBe(0)
        ->and(array_map(fn (Tool $tool) => $tool->name, $forced->tools))->toBe(array_map(fn (Tool $tool) => $tool->name, $first->tools))
        ->and(Tool::onlyStrict($forced->tools))->toBe([])
        ->and([$first->toolUse, $forced->toolUse])->toBe([ToolUse::Auto, ToolUse::None])
        ->and($forced->outputSchema?->name)->toBe(AnswerNoteTool::NAME)
        ->and($forced->outputSchema?->schema)->toBe($definition->parametersSchema)
        ->and($forced->messages)->toEqual($first->messages)
        ->and($forced->stablePrefix)->toEqual($first->stablePrefix)
        ->and(AnswerNoteTool::$runs)->toBe([['key' => TurnKey::call($turn->id, 2, 0), 'text' => 'Ozvu se zítra.']])
        ->and(CountingGate::$decided)->toBe(['answer_2'])
        ->and(Turns::steps($a))->toBe(['model_reply', 'model_reply', 'gate_decision:execute', 'tool_result'])
        ->and(array_map(fn (TurnEnd $end) => $end->reply->text(), TradesmanTestMode::$ended))->toBe(['Ozvu se zítra.', FORCED_JSON])
        ->and(array_map(fn (TurnEnd $end) => $end->returned, TradesmanTestMode::$ended))->toBe([0, 0])
        ->and($turn->state)->toBe('done')
        ->and(TradesmanTestMode::$fellBack)->toBe([])
        ->and(Turns::handoffs($a))->toBe([]);
});

it('režim, který vynucenou odpověď zase nepřijme, dostane zálohu svého důvodu; model se podruhé nevynucuje', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = forcedRoom($a);
    AnswerNoteTool::$fails = true;
    TradesmanTestMode::$finishes[] = TurnFinish::answer(FallbackReason::NoCustomerReply);
    $model = FakeModel::swap([Reply::withText('Ozvu se zítra.'), Reply::withText(FORCED_JSON), Reply::withText(FORCED_JSON)]);

    Turns::run($a, $room, AssistantMode::Tradesman);
    [$turn] = Turns::all($a);

    expect($model->remaining())->toBe(1)
        ->and(AnswerNoteTool::$runs)->toHaveCount(1)
        ->and(TradesmanTestMode::$ended)->toHaveCount(2)
        ->and(TradesmanTestMode::$fellBack)->toBe([$turn->id])
        ->and(Turns::handoffs($a))->toEqual([Turns::handoff($turn, 'no_customer_reply', customerNotified: false)]);
});

it('výtka po vynucené odpovědi model znovu nevolá: tah skončí zálohou stropu vrácených odpovědí', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = forcedRoom($a);
    TradesmanTestMode::$rebukes = ['Napiš to znovu.'];
    $model = FakeModel::swap([Reply::withText('Ozvu se zítra.'), Reply::withText(FORCED_JSON), Reply::withText('Nezavolá se.')]);

    Turns::run($a, $room, AssistantMode::Tradesman);
    [$turn] = Turns::all($a);

    expect($model->remaining())->toBe(1)
        ->and(Turns::handoffs($a))->toEqual([Turns::handoff($turn, 'retry_limit', customerNotified: false)]);
});

it('selhané vynucené volání (odpověď mimo schéma) se neopakuje a tah skončí zálohou režimu bez provedení nástroje', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = forcedRoom($a);
    $model = FakeModel::swap([Reply::withText('Ozvu se zítra.'), Reply::withText('Tohle není JSON.')]);

    Turns::run($a, $room, AssistantMode::Tradesman);
    [$turn] = Turns::all($a);

    expect($model->prompts())->toHaveCount(2)
        ->and(AnswerNoteTool::$runs)->toBe([])
        ->and(Turns::steps($a))->toBe(['model_reply', 'model_failure', 'proposal'])
        ->and(TradesmanTestMode::$ended)->toHaveCount(1)
        ->and(Turns::handoffs($a))->toEqual([Turns::handoff($turn, 'no_customer_reply', customerNotified: false)]);
});

it('režim bez nástroje na odpověď se schématem vynucenou odpověď nedostane: záloha bez dalšího volání modelu', function (?string $tool) {
    $a = Companies::create('Hájek instalatérství');
    $room = forcedRoom($a);
    TradesmanTestMode::$answerTool = $tool;
    $model = FakeModel::swap([Reply::withText('Ozvu se zítra.')]);

    Turns::run($a, $room, AssistantMode::Tradesman);
    [$turn] = Turns::all($a);

    expect($model->prompts())->toHaveCount(1)
        ->and(Turns::handoffs($a))->toEqual([Turns::handoff($turn, 'no_customer_reply', customerNotified: false)]);
})->with(['bez nástroje' => [null], 'nástroj bez schématu odpovědi' => ['lookup']]);

it('vynucená odpověď po čtecím nástroji nese celý rozhovor s jeho voláním a výsledkem', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = forcedRoom($a);
    $model = FakeModel::swap([Reply::withToolCall('lookup', [], id: 'call_lookup'), Reply::withText('Vše v pořádku.'), Reply::withText(FORCED_JSON)]);

    Turns::run($a, $room, AssistantMode::Tradesman);
    [$turn] = Turns::all($a);
    [, $last, $forced] = $model->prompts();

    expect($forced->messages)->toEqual($last->messages)
        ->and($forced->messages)->toHaveCount(3)
        ->and($forced->toolUse)->toBe(ToolUse::None)
        ->and(AnswerNoteTool::$runs)->toBe([['key' => TurnKey::call($turn->id, 5, 0), 'text' => 'Ozvu se zítra.']])
        ->and(Turns::steps($a))->toBe(['model_reply', 'gate_decision:execute', 'tool_result', 'model_reply', 'model_reply', 'gate_decision:execute', 'tool_result'])
        ->and($turn->state)->toBe('done');
});

it('useknutá vynucená odpověď se jako volání nástroje neprovede a tah skončí zálohou režimu', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = forcedRoom($a);
    TradesmanTestMode::$finishes[] = TurnFinish::answer(FallbackReason::NoCustomerReply);
    FakeModel::swap([Reply::withText('Ozvu se zítra.'), new Reply([new Text('{"text":"Ozvu')], StopReason::MaxTokens)]);

    Turns::run($a, $room, AssistantMode::Tradesman);
    [$turn] = Turns::all($a);

    expect(AnswerNoteTool::$runs)->toBe([])
        ->and(CountingGate::$decided)->toBe([])
        ->and(TradesmanTestMode::$ended)->toHaveCount(2)
        ->and(Turns::handoffs($a))->toEqual([Turns::handoff($turn, 'no_customer_reply', customerNotified: false)]);
});

it('po selhaném vynuceném volání a pádu v záloze obnovený tah nevynucuje znovu', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = forcedRoom($a);
    TradesmanTestMode::$finishes[] = TurnFinish::answer(FallbackReason::NoCustomerReply);
    FakeModel::swap([Reply::withText('Ozvu se zítra.'), Reply::withText('Tohle není JSON.')]);
    Turns::breakTurnEnd();

    expect(fn () => Turns::run($a, $room, AssistantMode::Tradesman))->toThrow(TurnFailed::class);

    Turns::repairInserts();
    $model = FakeModel::swap([Reply::withText(FORCED_JSON)]);
    Turns::run($a, $room, AssistantMode::Tradesman);
    [$turn] = Turns::all($a);

    expect($model->prompts())->toBe([])
        ->and(AnswerNoteTool::$runs)->toBe([])
        ->and(Turns::steps($a))->toBe(['model_reply', 'model_failure', 'proposal'])
        ->and(Turns::handoffs($a))->toEqual([Turns::handoff($turn, 'no_customer_reply', customerNotified: false)])
        ->and($turn->state)->toBe('done');
});

it('obnovený tah po pádu uprostřed vynucené odpovědi model nevolá a dokončí její volání se stejným klíčem a rozhodnutím brány', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = forcedRoom($a);
    AnswerNoteTool::$crashes = 1;
    FakeModel::swap([Reply::withText('Ozvu se zítra.'), Reply::withText(FORCED_JSON)]);

    expect(fn () => Turns::run($a, $room, AssistantMode::Tradesman))->toThrow(TurnFailed::class);

    $model = FakeModel::swap([]);
    Turns::run($a, $room, AssistantMode::Tradesman);
    [$turn] = Turns::all($a);
    $key = TurnKey::call($turn->id, 2, 0);

    expect($model->prompts())->toBe([])
        ->and(array_column(AnswerNoteTool::$runs, 'key'))->toBe([$key, $key])
        ->and(CountingGate::$decided)->toBe(['answer_2'])
        ->and(Turns::steps($a))->toBe(['model_reply', 'model_reply', 'gate_decision:execute', 'tool_result'])
        ->and(TradesmanTestMode::$ended)->toHaveCount(2)
        ->and($turn->state)->toBe('done');
});

it('záloha po pádu uprostřed vynucené odpovědi uvede její nástroj mezi čekajícími', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = forcedRoom($a);
    AnswerNoteTool::$crashes = 1;
    FakeModel::swap([Reply::withText('Ozvu se zítra.'), Reply::withText(FORCED_JSON)]);
    expect(fn () => Turns::run($a, $room, AssistantMode::Tradesman))->toThrow(TurnFailed::class);
    [$turn] = Turns::all($a);
    Queue::fake();

    app()->call([new RecoverAssistantTurn($a->id, 'room', $room, AssistantMode::Tradesman, $turn->id, 1), 'handle']);

    expect(Turns::handoffs($a))->toEqual([Turns::handoff($turn, 'retries_exhausted', customerNotified: false, pendingTools: [
        ['reply_seq' => 2, 'tool_index' => 0, 'tool_name' => AnswerNoteTool::NAME],
    ])]);
});

it('nečitelný záznam selhaného vynuceného volání se bere jako pokus: obnova po pádu v záloze nevynucuje znovu', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = forcedRoom($a);
    TradesmanTestMode::$finishes[] = TurnFinish::answer(FallbackReason::NoCustomerReply);
    FakeModel::swap([Reply::withText('Ozvu se zítra.'), Reply::withText('Tohle není JSON.')]);
    Turns::breakTurnEnd();
    expect(fn () => Turns::run($a, $room, AssistantMode::Tradesman))->toThrow(TurnFailed::class);
    Turns::repairInserts();

    // Záznam selhaného vynuceného volání mezitím zmizel (retence, výmaz).
    $failed = CompanyContext::run($a->id, fn () => DB::table('assistant_turn_steps')->where('kind', 'model_failure')->value('model_call_id'));
    DB::connection(Connections::RETENTION)->table('model_calls')->where('id', $failed)->delete();
    $model = FakeModel::swap([Reply::withText(FORCED_JSON)]);
    Turns::run($a, $room, AssistantMode::Tradesman);
    [$turn] = Turns::all($a);

    expect($model->prompts())->toBe([])
        ->and(AnswerNoteTool::$runs)->toBe([])
        ->and(Turns::handoffs($a))->toEqual([Turns::handoff($turn, 'no_customer_reply', customerNotified: false)]);
});

it('odpověď, která volala nástroj a tím tah ukončila, se nevynucuje: záloha režimu bez dalšího volání modelu', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = forcedRoom($a);
    AnswerNoteTool::$endsTurn = true;
    $model = FakeModel::swap([Reply::withToolCall(AnswerNoteTool::NAME, ['text' => 'Ozvu se.'], id: 'call_note'), Reply::withText(FORCED_JSON)]);

    Turns::run($a, $room, AssistantMode::Tradesman);
    [$turn] = Turns::all($a);

    expect($model->prompts())->toHaveCount(1)
        ->and(AnswerNoteTool::$runs)->toHaveCount(1)
        ->and(Turns::handoffs($a))->toEqual([Turns::handoff($turn, 'no_customer_reply', customerNotified: false)]);
});

it('vynucená odpověď, jejíž nástroj po nasazení zmizel z katalogu, se po pádu neobnoví naslepo', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = forcedRoom($a);
    AnswerNoteTool::$crashes = 1;
    FakeModel::swap([Reply::withText('Ozvu se zítra.'), Reply::withText(FORCED_JSON)]);
    expect(fn () => Turns::run($a, $room, AssistantMode::Tradesman))->toThrow(TurnFailed::class);

    $tools = array_filter(iterator_to_array(app()->tagged(AssistantServiceProvider::TOOLS), false), fn (TurnTool $tool) => $tool->name() !== AnswerNoteTool::NAME);
    app()->instance(TurnTools::class, new TurnTools($tools));
    $model = FakeModel::swap([]);
    Turns::run($a, $room, AssistantMode::Tradesman);
    [$turn] = Turns::all($a);

    expect($model->prompts())->toBe([])
        ->and(AnswerNoteTool::$runs)->toHaveCount(1)
        ->and($turn->state)->toBe('failed')
        ->and(Turns::handoffs($a)[0]['payload']['reason'] ?? null)->toBe('unrecoverable_record');
});

it('tah zrušený po pádu uprostřed vynucené odpovědi obnova nedokončí', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = forcedRoom($a);
    AnswerNoteTool::$crashes = 1;
    FakeModel::swap([Reply::withText('Ozvu se zítra.'), Reply::withText(FORCED_JSON)]);
    expect(fn () => Turns::run($a, $room, AssistantMode::Tradesman))->toThrow(TurnFailed::class);
    $turn = Turns::first($a);
    app(TurnJournal::class)->cancelRunning($turn->companyId, $turn->subjectType, $turn->subjectId, $turn->lastInputId);

    $model = FakeModel::swap([]);
    Turns::run($a, $room, AssistantMode::Tradesman);

    expect($model->prompts())->toBe([])
        ->and(AnswerNoteTool::$runs)->toHaveCount(1)
        ->and(Turns::all($a)[0]->state)->toBe('cancelled')
        ->and(Turns::handoffs($a))->toBe([]);
});

it('zrušený tah vynucenou odpověď nedostane', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = forcedRoom($a);
    TradesmanTestMode::$finishing = fn (TurnEnd $end) => app(TurnJournal::class)->cancelRunning($end->turn->companyId, $end->turn->subjectType, $end->turn->subjectId, $end->turn->lastInputId);
    $model = FakeModel::swap([Reply::withText('Ozvu se zítra.'), Reply::withText(FORCED_JSON)]);

    Turns::run($a, $room, AssistantMode::Tradesman);

    expect($model->remaining())->toBe(1)
        ->and(AnswerNoteTool::$runs)->toBe([])
        ->and(Turns::all($a)[0]->state)->toBe('cancelled')
        ->and(Turns::handoffs($a))->toBe([]);
});
