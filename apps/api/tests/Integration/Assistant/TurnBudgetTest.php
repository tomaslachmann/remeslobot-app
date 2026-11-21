<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Ai\StopReason;
use App\Domain\Ai\Text;
use App\Domain\Ai\ToolCall;
use App\Domain\Ai\Usage;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Budget\TurnBudget;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Modes\Watcher\Decisions\AssistantDecision;
use App\Domain\Assistant\Modes\Watcher\Decisions\DecisionKind;
use App\Domain\Assistant\Modes\Watcher\Decisions\DecisionReason;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Tools\ListRecords\ListRecordsTool;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyCustomerTool;
use App\Domain\Assistant\TurnFailed;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTestMode;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Rooms;

/*
 * Strop útraty tahu (#1273, rozhodnutí zakladatele 21. 11. 2026: „B: peníze + opakování“), šev 3 s fake modelem
 * za portem. Cena volání jde z ceníku Sonnetu (2 USD za milion vstupních tokenů, tedy 2 µUSD za token) do
 * `assistant_turns.cost_microusd` a smyčka ji čte před každým voláním modelu.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | zákazník, první volání stojí celý štědrý rozpočet, pak chce nástroj | model se už nezavolá; řemeslník předání `turn_budget`, zákazník šablonu předání jako na stropu volání |
 * | zákazník, text bez nástroje za celý rozpočet | vynucená odpověď se nezavolá, záloha `turn_budget` a šablona předání |
 * | útrata přesně na rozpočtu | model se už nezavolá, tah `done` s důvodem `turn_budget` v deníku tahu |
 * | útrata o 1 µUSD pod rozpočtem | tah běží beze změny: model se zavolá znovu, bez zálohy a bez důvodu v deníku |
 * | režim vrátí odpověď s výtkou po vyčerpání | další pokus se nezavolá, záloha `turn_budget` |
 * | obnova tahu, jehož selhané volání vyčerpalo rozpočet | první volání obnovy se nezavolá, záloha `turn_budget` |
 * | Hlídač na pojistce volání s vyčerpaným rozpočtem | vynucené mlčení se nezavolá, mlčení `no_decision` a důvod `turn_budget` |
 * | poslední volání vyčerpá rozpočet a režim konec přijme | tah skončí beze změny, bez zálohy (řemeslník i zákazník s odpovědí) |
 * | strop podle jména režimu v konfiguraci | vlastní strop režimu, jinak výchozí; nekladný strop je chyba konfigurace |
 * | záloha jiného důvodu (strop volání) | deník tahu nese její důvod (`tool_limit`) |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Turns::registerTestModules();
    config(['ai.model' => 'claude-sonnet-5-5']);
});

const BUDGET_PHONE = '+420777123456';

/** Šablona předání s oznámením AI výchozí persony: tutéž zákazník dostane na stropu volání nástrojů. */
const BUDGET_HANDOFF_SMS = 'Dobrý den, jsem Bára, AI asistentka řemeslníka. Tohle vám řekne řemeslník sám, napíšu mu to.';

/** Výchozí strop útraty tahu z konfigurace: štědrá hodnota, kterou mají všechny režimy. */
function budgetDefault(): int
{
    return (int) config('assistant.turn_budget.default_microusd');
}

/** Volání modelu za `$microusd` µUSD na Sonnetu. */
function costing(int $microusd): Usage
{
    return new Usage(inputTokens: intdiv($microusd, 2));
}

it('zákazník: po volání, které vyčerpá rozpočet, se model už nezavolá a zákazník dostane šablonu předání jako na stropu', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = (string) Rooms::sms($a, BUDGET_PHONE, 'Je volno ve čtvrtek?')->roomId;
    $model = FakeModel::swap([
        Reply::withToolCall('lookup', [], id: 'call_1', usage: costing(budgetDefault())),
        Reply::withText('Tohle se už nezavolá.'),
    ]);

    Turns::run($a, $room);
    [$turn] = Turns::all($a);

    expect($model->remaining())->toBe(1)
        ->and($turn->cost_microusd)->toBe(budgetDefault())
        ->and($turn->state)->toBe('done')
        ->and($turn->fallback_reason)->toBe('turn_budget')
        ->and(Turns::steps($a))->toBe(['model_reply', 'gate_decision:execute', 'tool_result', 'proposal'])
        ->and(Turns::handoffs($a))->toEqual([Turns::handoff($turn, 'turn_budget', customerNotified: true)])
        ->and(Turns::outbound($a, $room))->toBe([['channel' => 'sms', 'body' => BUDGET_HANDOFF_SMS]]);
});

it('zákazník: text bez nástroje za celý rozpočet vynucenou odpověď nezavolá, tah skončí zálohou rozpočtu', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = (string) Rooms::sms($a, BUDGET_PHONE, 'Kolik stojí výměna baterie?')->roomId;
    $model = FakeModel::swap([Reply::withText('Stojí to 500 Kč.', costing(budgetDefault())), ReplyTurns::forcedFails()]);

    Turns::run($a, $room);
    [$turn] = Turns::all($a);

    expect($model->remaining())->toBe(1)
        ->and($turn->fallback_reason)->toBe('turn_budget')
        ->and(Turns::steps($a))->toBe(['model_reply', 'proposal'])
        ->and(Turns::handoffs($a))->toEqual([Turns::handoff($turn, 'turn_budget', customerNotified: true)])
        ->and(Turns::outbound($a, $room))->toBe([['channel' => 'sms', 'body' => BUDGET_HANDOFF_SMS]]);
});

it('útrata přesně na rozpočtu režimu: model se už nezavolá a deník tahu nese důvod rozpočtu', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = (string) Rooms::hiddenCall($a, 'call-1')->roomId;
    config(['assistant.turn_budget.modes.tradesman' => 2000]);
    $model = FakeModel::swap([Reply::withToolCall('lookup', [], id: 'call_1', usage: costing(2000)), Reply::withText('Tohle se nezavolá.')]);

    Turns::run($a, $room, AssistantMode::Tradesman);
    [$turn] = Turns::all($a);

    expect($model->remaining())->toBe(1)
        ->and($turn->state)->toBe('done')
        ->and($turn->error)->toBeNull()
        ->and($turn->fallback_reason)->toBe('turn_budget')
        ->and(TradesmanTestMode::$ended)->toBe([])
        ->and(TradesmanTestMode::$fellBack)->toBe([$turn->id])
        ->and(Turns::handoffs($a))->toEqual([Turns::handoff($turn, 'turn_budget', customerNotified: false)]);
});

it('tah pod rozpočtem běží beze změny: model se zavolá znovu a tah skončí bez zálohy', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = (string) Rooms::hiddenCall($a, 'call-1')->roomId;
    config(['assistant.turn_budget.modes.tradesman' => 2001]);
    $model = FakeModel::swap([Reply::withToolCall('lookup', [], id: 'call_1', usage: costing(2000)), Reply::withText('Hotovo.')]);

    Turns::run($a, $room, AssistantMode::Tradesman);
    [$turn] = Turns::all($a);

    expect($model->remaining())->toBe(0)
        ->and($turn->state)->toBe('done')
        ->and($turn->fallback_reason)->toBeNull()
        ->and(TradesmanTestMode::$ended)->toHaveCount(1)
        ->and(TradesmanTestMode::$fellBack)->toBe([])
        ->and(Turns::handoffs($a))->toBe([]);
});

it('odpověď vrácená s výtkou po vyčerpání rozpočtu další pokus nezavolá', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = (string) Rooms::hiddenCall($a, 'call-1')->roomId;
    config(['assistant.turn_budget.modes.tradesman' => 2000]);
    TradesmanTestMode::$rebukes = ['Napiš to jinak.'];
    $model = FakeModel::swap([Reply::withText('Poznamenáno.', costing(2000)), Reply::withText('Tohle se nezavolá.')]);

    Turns::run($a, $room, AssistantMode::Tradesman);
    [$turn] = Turns::all($a);

    expect($model->remaining())->toBe(1)
        ->and(TradesmanTestMode::$ended)->toHaveCount(1)
        ->and($turn->fallback_reason)->toBe('turn_budget')
        ->and(Turns::handoffs($a))->toEqual([Turns::handoff($turn, 'turn_budget', customerNotified: false)]);
});

it('obnova tahu, jehož selhané volání rozpočet vyčerpalo, model znovu nezavolá', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = (string) Rooms::hiddenCall($a, 'call-1')->roomId;
    config(['assistant.turn_budget.modes.tradesman' => 2000]);
    // NUL v textu odpověď neuloží: volání selže, ale útrata se do tahu započte.
    $model = FakeModel::swap([new Reply([new Text("Odpo\0věď")], StopReason::EndTurn, costing(2000)), Reply::withText('Tohle se nezavolá.')]);

    expect(fn () => Turns::run($a, $room, AssistantMode::Tradesman))->toThrow(TurnFailed::class);
    Turns::run($a, $room, AssistantMode::Tradesman);
    [$turn] = Turns::all($a);

    expect($model->remaining())->toBe(1)
        ->and($turn->cost_microusd)->toBe(2000)
        ->and($turn->state)->toBe('done')
        ->and($turn->fallback_reason)->toBe('turn_budget')
        ->and(Turns::steps($a))->toBe(['model_failure', 'proposal']);
});

it('Hlídač na pojistce volání s vyčerpaným rozpočtem vynucené mlčení nezavolá: mlčení `no_decision` a důvod rozpočtu', function () {
    Queue::fake([RunAssistantTurn::class]);
    $a = Companies::create('Hájek podlahy');
    $room = (string) Rooms::sms($a, BUDGET_PHONE, 'Kape mi baterie.')->roomId;
    CompanyActions::run($a, new RecordCue('room', $room, CueKind::Event, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), (string) $a->today()));
    $limit = app(TurnModes::class)->of(AssistantMode::Watcher)->toolCallLimit();
    $read = fn (int $n, ?Usage $usage = null) => Reply::withToolCall(ListRecordsTool::NAME, ['kind' => 'people'], id: "call_read_{$n}", usage: $usage);
    // Rozpočet vyčerpá až poslední čtení pod pojistkou: smyčka do té doby volá model dál.
    $model = FakeModel::swap([
        ...array_map($read, range(1, $limit - 1)),
        $read($limit, costing(budgetDefault())),
        ReplyTurns::forcedSilence('nothing_new'),
    ]);

    Turns::run($a, $room, AssistantMode::Watcher);
    [$turn] = Turns::all($a);
    $decisions = CompanyContext::run($a->id, fn () => AssistantDecision::query()->get()->all());

    expect($model->remaining())->toBe(1)
        ->and($turn->mode)->toBe('watcher')
        ->and($turn->fallback_reason)->toBe('turn_budget')
        ->and($decisions)->toHaveCount(1)
        ->and($decisions[0]->kind)->toBe(DecisionKind::Silent)
        ->and($decisions[0]->reason)->toBe(DecisionReason::NoDecision)
        ->and(Turns::handoffs($a))->toBe([]);
});

it('záloha jiného důvodu zapíše do deníku tahu svůj důvod', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = (string) Rooms::hiddenCall($a, 'call-1')->roomId;
    TradesmanTestMode::$limit = 1;
    FakeModel::swap([new Reply([new ToolCall('call_1', 'lookup', '{}')], StopReason::ToolCall), Reply::withText('Tohle se nezavolá.')]);

    Turns::run($a, $room, AssistantMode::Tradesman);

    expect(Turns::all($a)[0]->fallback_reason)->toBe('tool_limit');
});

it('poslední volání vyčerpá rozpočet a režim konec přijme: tah skončí beze změny, bez zálohy', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = (string) Rooms::hiddenCall($a, 'call-1')->roomId;
    config(['assistant.turn_budget.modes.tradesman' => 2000]);
    $model = FakeModel::swap([Reply::withText('Hotovo.', costing(2000))]);

    Turns::run($a, $room, AssistantMode::Tradesman);
    [$turn] = Turns::all($a);

    expect($model->remaining())->toBe(0)
        ->and($turn->cost_microusd)->toBe(2000)
        ->and($turn->state)->toBe('done')
        ->and($turn->fallback_reason)->toBeNull()
        ->and(TradesmanTestMode::$ended)->toHaveCount(1)
        ->and(TradesmanTestMode::$fellBack)->toBe([])
        ->and(Turns::handoffs($a))->toBe([]);
});

it('zákazník: odpověď, která vyčerpá rozpočet, odejde a šablona předání za ní nepřijde', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = (string) Rooms::sms($a, BUDGET_PHONE, 'Je volno ve čtvrtek?')->roomId;
    // Kontrola tvrzení je volání stranou: do stropu tahu nepatří a odpověď po ní odejde.
    FakeModel::swap([
        Reply::withToolCall(ReplyCustomerTool::NAME, ['text' => 'Řemeslník se vám ozve.', 'claims' => []], id: 'call_reply', usage: costing(budgetDefault())),
        ReplyTurns::checkPasses(),
    ]);

    Turns::run($a, $room);
    [$turn] = Turns::all($a);
    $outbound = Turns::outbound($a, $room);

    expect($turn->cost_microusd)->toBe(budgetDefault())
        ->and($turn->state)->toBe('done')
        ->and($turn->fallback_reason)->toBeNull()
        ->and($outbound)->toHaveCount(1)
        ->and($outbound[0]['body'])->toEndWith('Řemeslník se vám ozve.')
        ->and(Turns::handoffs($a))->toBe([]);
});

it('strop útraty tahu je podle jména režimu v konfiguraci, jinak výchozí; nekladný strop je chyba konfigurace', function () {
    $modes = app(TurnModes::class);
    $budget = app(TurnBudget::class);
    config(['assistant.turn_budget.default_microusd' => 700, 'assistant.turn_budget.modes' => ['tradesman' => 300]]);

    expect($budget->limit($modes->of(AssistantMode::Tradesman)))->toBe(300)
        ->and($budget->limit($modes->of(AssistantMode::Customer)))->toBe(700)
        ->and(budgetDefault())->toBe(700);

    config(['assistant.turn_budget.modes' => ['tradesman' => 0]]);

    expect(fn () => $budget->limit($modes->of(AssistantMode::Tradesman)))->toThrow(LogicException::class);
});
