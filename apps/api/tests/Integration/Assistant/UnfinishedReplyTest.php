<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Message;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\StopReason;
use App\Domain\Ai\Text;
use App\Domain\Ai\ToolCall;
use App\Domain\Ai\ToolResult;
use App\Domain\Assistant\ClaimChecks\ClaimCheck;
use App\Domain\Assistant\Internal\TurnLoop;
use App\Domain\Assistant\Tools\AskForDecision\AskForDecisionTool;
use App\Domain\Assistant\Tools\FreeSlots\CalendarEvidence;
use App\Domain\Assistant\Tools\FreeSlots\FreeSlotsTool;
use App\Domain\Assistant\Tools\FreeTime\FreeTimeTool;
use App\Domain\Assistant\Tools\GetTotal\GetTotalTool;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Assistant\UnfinishedReply;
use App\Domain\Conversation\Kinds\TextAssistant\TextAssistantKind;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\RecordTools;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Drawer\SummedRecordKind;

/*
 * Tah nekončí tichem ani useknutou odpovědí (#1712): jádro čte důvod zastavení modelu ({@see UnfinishedReply}).
 * Řádky tabulky chování z ticketu v režimu řemeslník nad skutečným režimem s fake modelem: odpověď, která neskončila
 * řádně, jde Báře zpět s výtkou a po stropu vrácených odpovědí dostane řemeslník předání `unfinished_reply`, ne ticho.
 * Hlídač, zákazník a hledání jsou v `UnfinishedReplyModesTest`.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    TradesmanTurns::install();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
});

afterEach(fn () => Turns::repairInserts());

/** Odpověď useknutá důvodem `$reason`, s textem `$text`. */
function unfinishedCut(string $text, StopReason $reason = StopReason::MaxTokens): Reply
{
    return new Reply($text === '' ? [] : [new Text($text)], $reason);
}

/** Volání, které skončí chybou (rozsah pozpátku): nástroj proběhne, ale řemeslník blok nedostane. */
function unfinishedFailingCall(): Reply
{
    return Reply::withToolCall(FreeTimeTool::NAME, ['from' => '2026-11-12', 'to' => '2026-11-10'], id: 'call_free');
}

/** @return list<mixed> odpovědi parťáka, které řemeslník v rozhovoru dostal */
function unfinishedAnswers(Appointments $scene): array
{
    return array_values(array_map(fn (array $entry) => $entry[1]['text'], array_filter(TradesmanTurns::entries($scene), fn (array $entry) => $entry[0] === TextAssistantKind::NAME)));
}

/** Poslední zpráva, kterou model dostal ve volání `$call` tahu. */
function unfinishedLastSaid(FakeModel $model, int $call): Message
{
    return array_last($model->prompts()[$call]->messages);
}

/** Předání tahu scény s důvodem `$reason`. */
function unfinishedHandoff(Appointments $scene, string $reason): void
{
    [$turn] = Turns::all($scene->company);

    expect(Turns::handoffs($scene->company))->toEqual([Turns::handoff($turn, $reason, customerNotified: false)])
        ->and($turn->state)->toBe('done');
}

it('model po nástrojích vrátí prázdnou odpověď: jádro ji vrátí modelu s výtkou a řemeslník dostane větu', function () {
    $scene = Appointments::scene();
    $model = TradesmanTurns::ask($scene, 'Kdy mám volno?', [unfinishedFailingCall(), Reply::withText(''), Reply::withText('Kalendář se mi teď nepovedlo přečíst.')]);

    expect($model->remaining())->toBe(0)
        ->and(unfinishedLastSaid($model, 2))->toEqual(Message::user(UnfinishedReply::EMPTY_REBUKE))
        ->and(unfinishedAnswers($scene))->toBe(['Kalendář se mi teď nepovedlo přečíst.'])
        ->and(Turns::handoffs($scene->company))->toBe([])
        ->and(Turns::all($scene->company)[0]->state)->toBe('done');
});

it('prázdná odpověď ani po výtkách: řemeslník dostane předání unfinished_reply a model se po stropu nevolá', function () {
    $scene = Appointments::scene();
    $model = TradesmanTurns::ask($scene, 'Kdy mám volno?', [unfinishedFailingCall(), ...array_fill(0, TurnLoop::MAX_RETURNED_ANSWERS + 2, Reply::withText(''))]);

    expect($model->prompts())->toHaveCount(1 + TurnLoop::MAX_RETURNED_ANSWERS + 1)
        ->and(unfinishedAnswers($scene))->toBe([]);
    unfinishedHandoff($scene, 'unfinished_reply');
});

it('prázdná odpověď po bloku z nástroje stačí jako dnes: model se znovu nevolá', function () {
    $scene = Appointments::scene();
    $model = TradesmanTurns::ask($scene, 'Kdy mám zítra volno?', [Reply::withToolCall(FreeTimeTool::NAME, ['from' => '2026-11-10', 'to' => '2026-11-10']), Reply::withText(''), Reply::withText('Tohle se nezavolá.')]);

    expect($model->remaining())->toBe(1)
        ->and(TradesmanTurns::lastBlock($scene))->not->toBeNull()
        ->and(Turns::handoffs($scene->company))->toBe([])
        ->and(Turns::all($scene->company)[0]->state)->toBe('done');
});

it('prázdná odpověď po otázce s možnostmi stačí: odpovědí je otázka (#1816) a model se znovu nevolá', function () {
    Queue::fake();
    $scene = Appointments::scene();
    $model = TradesmanTurns::ask($scene, 'Mám jet dopoledne, nebo odpoledne?', [Reply::withToolCall(AskForDecisionTool::NAME, ['topic_kind' => 'other', 'question' => 'Dopoledne, nebo odpoledne?']), Reply::withText(''), Reply::withText('Tohle se nezavolá.')]);

    expect($model->remaining())->toBe(1)
        // Otázka v rozhovoru je konec odpovědi, ne karta; předání tah nezaložil.
        ->and(Turns::handoffs($scene->company))->toBe([])
        ->and(Turns::all($scene->company)[0]->state)->toBe('done');
});

it('odpověď useknutá limitem délky neodejde jako hotová: model ji dostane zpět a řemeslník jen dokončenou', function () {
    $scene = Appointments::scene();
    $model = TradesmanTurns::ask($scene, 'Co mám zítra?', [unfinishedCut('Zítra máš ráno Nováka a pak'), Reply::withText('Zítra máš ráno Nováka a odpoledne volno.')]);

    expect($model->remaining())->toBe(0)
        ->and(unfinishedLastSaid($model, 1))->toEqual(Message::user(UnfinishedReply::CUT_REBUKE))
        ->and(unfinishedAnswers($scene))->toBe(['Zítra máš ráno Nováka a odpoledne volno.'])
        ->and(Turns::handoffs($scene->company))->toBe([]);
});

it('useknutá i po výtkách: řemeslník dostane předání unfinished_reply a useknutý text ne', function (StopReason $reason) {
    $scene = Appointments::scene();
    $model = TradesmanTurns::ask($scene, 'Co mám zítra?', array_fill(0, TurnLoop::MAX_RETURNED_ANSWERS + 2, unfinishedCut('Zítra máš', $reason)));

    expect($model->prompts())->toHaveCount(TurnLoop::MAX_RETURNED_ANSWERS + 1)
        ->and(unfinishedAnswers($scene))->toBe([]);
    unfinishedHandoff($scene, 'unfinished_reply');
})->with([StopReason::MaxTokens, StopReason::Unknown]);

it('limit délky uprostřed volání nástroje: nástroj se neprovede a „zapíšu to“ řemeslníkovi neodejde', function () {
    $scene = Appointments::scene();
    // Port nedopsané volání zahodí: zbude jen text před ním a důvod max_tokens.
    $model = TradesmanTurns::ask($scene, 'Kdy mám zítra volno?', [
        unfinishedCut('Mrknu do kalendáře a zapíšu to.'),
        Reply::withToolCall(FreeTimeTool::NAME, ['from' => '2026-11-10', 'to' => '2026-11-10']),
        Reply::withText('Zítra máš volno od deseti.'),
    ]);

    expect($model->remaining())->toBe(0)
        ->and(unfinishedLastSaid($model, 1))->toEqual(Message::user(UnfinishedReply::CUT_REBUKE))
        ->and(UnfinishedReply::CUT_REBUKE)->toContain('to volání se neprovedlo')
        ->and(unfinishedAnswers($scene))->toBe(['Zítra máš volno od deseti.'])
        ->and(Turns::steps($scene->company))->toBe(['model_reply', 'model_reply', 'gate_decision:execute', 'tool_result', 'model_reply']);
});

it('limit délky za úplným voláním: úplné volání se provede a model za jeho výsledkem dostane větu, že se zbytek neprovedl', function () {
    $scene = Appointments::scene();
    // Port nedopsané druhé volání zahodil; zbylo úplné volání a důvod max_tokens.
    $cut = new Reply([new ToolCall('call_free', FreeTimeTool::NAME, '{"from":"2026-11-10","to":"2026-11-10"}')], StopReason::MaxTokens);
    $model = TradesmanTurns::ask($scene, 'Kdy mám zítra a pozítří volno?', [$cut, Reply::withText('Zítra máš volno, pozítří jsem nečetla.')]);
    $results = unfinishedLastSaid($model, 1)->content;

    expect($model->remaining())->toBe(0)
        ->and(TradesmanTurns::lastBlock($scene))->not->toBeNull()
        ->and($results)->toHaveCount(1)
        ->and($results[0])->toBeInstanceOf(ToolResult::class)
        ->and($results[0]->text())->toEndWith(UnfinishedReply::CUT_NOTICE)
        ->and(Turns::steps($scene->company))->toBe(['model_reply', 'gate_decision:execute', 'tool_result', 'model_reply']);
});

it('řádně ukončené volání větu o useknutí nenese', function () {
    $scene = Appointments::scene();
    $model = TradesmanTurns::ask($scene, 'Kdy mám zítra volno?', [Reply::withToolCall(FreeTimeTool::NAME, ['from' => '2026-11-10', 'to' => '2026-11-10']), Reply::withText('Zítra máš volno.')]);

    expect(unfinishedLastSaid($model, 1)->content[0]->text())->not->toContain(UnfinishedReply::CUT_NOTICE);
});

it('výsledek volných časů s větou jádra dá kontrole stejný podklad o kalendáři jako bez ní', function () {
    $call = new ToolCall('call_slots', FreeSlotsTool::NAME, '{"kind":"survey","from":"2026-11-11","to":"2026-11-12"}');
    $result = new ToolResult('call_slots', '{"source":"list_free_slots","body":{"earliest_start":"2026-11-10T08:00:00+01:00"}}');

    expect(CalendarEvidence::of([[$call, $result->withNote(ToolResult::CORE, UnfinishedReply::CUT_NOTICE)]]))
        ->toBe([['kind' => ClaimCheck::CALENDAR_CHECKED, 'content' => ['tool' => FreeSlotsTool::NAME, 'days' => [['from' => '2026-11-11', 'to' => '2026-11-12']]]]]);
});

it('useknutí a kontrola částek sdílí strop: po useknuté odpovědi a vymyšlené částce odejde věta bez částky', function () {
    ['scene' => $scene] = RecordTools::scene();
    SummedRecordKind::register(['Adam Novák' => 'payer-net', 'Bedřich Novák' => 'cash']);
    app()->forgetInstance(TurnTools::class);
    TradesmanTurns::install();
    TradesmanTurns::scriptedChecks();
    $model = TradesmanTurns::ask($scene, 'Kolik mi lidi dluží?', [
        Reply::withToolCall(GetTotalTool::NAME, ['kind' => SummedRecordKind::NAME, 'measure' => SummedRecordKind::OWED], id: 'call_total'),
        unfinishedCut('Lidi ti dluží 12'),
        Reply::withText('Lidi ti dluží 12 400 Kč.'),
        ReplyTurns::checkFinds('12 400 Kč'),
        Reply::withText('Tohle už nikdo nečte.'),
    ]);

    expect($model->remaining())->toBe(1)
        ->and(unfinishedAnswers($scene))->toBe(['Tu částku ti teď s jistotou neřeknu, zkus se zeptat jinak.'])
        ->and(Turns::handoffs($scene->company))->toBe([])
        ->and(Turns::all($scene->company)[0]->state)->toBe('done');
});

it('model odmítne odpovědět nebo dojde kontextové okno: rovnou předání, žádný další pokus a žádné ticho', function (StopReason $reason) {
    $scene = Appointments::scene();
    $model = TradesmanTurns::ask($scene, 'Co mám zítra?', [unfinishedCut('', $reason), Reply::withText('Tohle se nezavolá.')]);

    expect($model->remaining())->toBe(1)
        ->and(unfinishedAnswers($scene))->toBe([]);
    unfinishedHandoff($scene, 'unfinished_reply');
})->with([StopReason::Refused, StopReason::ContextExceeded]);

it('řádný konec s textem je jako dnes: jedno volání, odpověď řemeslníkovi, žádné předání', function () {
    $scene = Appointments::scene();
    $model = TradesmanTurns::ask($scene, 'Co mám zítra?', [Reply::withText('Zítra máš volno.')]);

    expect($model->prompts())->toHaveCount(1)
        ->and(array_map(fn (Prompt $prompt) => $prompt->purpose, $model->prompts()))->toBe([Prompt::PURPOSE_TURN])
        ->and(unfinishedAnswers($scene))->toBe(['Zítra máš volno.'])
        ->and(Turns::handoffs($scene->company))->toBe([]);
});
