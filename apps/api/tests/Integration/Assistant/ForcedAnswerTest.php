<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantServiceProvider;
use App\Domain\Assistant\FallbackReason;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\RecoverAssistantTurn;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Assistant\TurnEnd;
use App\Domain\Assistant\TurnFailed;
use App\Domain\Assistant\TurnFinish;
use App\Domain\Company\Company;
use App\Domain\Proposals\TurnKey;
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
 * schématu nástroje na odpověď. Jádro udělá nejvýš jedno volání bez nástrojů se schématem odpovědi
 * a JSON provede jako volání nástroje. Režim je registrovaný jen v testu, jádro se podle režimu nevětví.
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

it('text bez nástroje dostane jedno vynucené volání bez nástrojů se schématem odpovědi a JSON projde jako volání nástroje s klíčem kroku', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = forcedRoom($a);
    $model = FakeModel::swap([Reply::withText('Ozvu se zítra.'), Reply::withText(FORCED_JSON)]);

    Turns::run($a, $room, AssistantMode::Tradesman);
    [$turn] = Turns::all($a);
    [$first, $forced] = $model->prompts();
    $definition = app(TurnTools::class)->get(AnswerNoteTool::NAME)->definition();

    expect($model->remaining())->toBe(0)
        ->and($forced->tools)->toBe([])
        ->and($forced->outputSchema?->name)->toBe(AnswerNoteTool::NAME)
        ->and($forced->outputSchema?->schema)->toBe($definition->parametersSchema)
        ->and($forced->messages)->toEqual($first->messages)
        ->and($forced->stablePrefix)->toEqual($first->stablePrefix)
        ->and(AnswerNoteTool::$runs)->toBe([['key' => TurnKey::call($turn->id, 2, 0), 'text' => 'Ozvu se zítra.']])
        ->and(CountingGate::$decided)->toBe(['answer_2'])
        ->and(Turns::steps($a))->toBe(['model_reply', 'model_reply', 'gate_decision:execute', 'tool_result'])
        ->and(array_map(fn (TurnEnd $end) => $end->reply->text(), TradesmanTestMode::$ended))->toBe(['Ozvu se zítra.', FORCED_JSON])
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

it('režim bez nástroje na odpověď vynucenou odpověď nedostane: záloha bez dalšího volání modelu', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = forcedRoom($a);
    TradesmanTestMode::$answerTool = null;
    $model = FakeModel::swap([Reply::withText('Ozvu se zítra.')]);

    Turns::run($a, $room, AssistantMode::Tradesman);
    [$turn] = Turns::all($a);

    expect($model->prompts())->toHaveCount(1)
        ->and(Turns::handoffs($a))->toEqual([Turns::handoff($turn, 'no_customer_reply', customerNotified: false)]);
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
