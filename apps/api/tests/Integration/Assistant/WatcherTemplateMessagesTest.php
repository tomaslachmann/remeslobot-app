<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Ai\StopReason;
use App\Domain\Ai\ToolCall;
use App\Domain\Appointments\DayBefore\TomorrowConfirmTemplate;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Gate\ToolInput\ToolInputStep;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Modes\Watcher\Decisions\AssistantDecision;
use App\Domain\Assistant\Modes\Watcher\Decisions\DecisionKind;
use App\Domain\Assistant\Replies\ReceiptConfirmationTemplate;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Tools\AskForDecision\AskForDecisionTool;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\ReceiptConfirmation\ReceiptConfirmationOffer;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\TomorrowConfirm\TomorrowConfirmOffer;
use App\Domain\Assistant\Tools\SendCustomerTemplate\SendCustomerTemplateTool;
use App\Domain\Company\Company;
use App\Domain\Proposals\Proposal;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\AiDisclosure;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Outbound;
use Tests\Support\Rooms\RecordingOutbound;

/*
 * Myšlení píše zákazníkovi jen šablonou (#227 část 1/2, ADR 0044; zakladatel 5. 11. 2026: „Neutrální šablony
 * sama (Recommended)“), šev 3 s fake modelem nad podnětem místnosti a šev 1 (odchozí zprávy jako záznam):
 *
 * | Situace | Výsledek |
 * |---|---|
 * | neutrální šablona připomenutí s tvrzením domluveného termínu | jedna zpráva přes `CustomerOutbox`, `initiated_by = assistant`, s oznámením AI, bez ptaní |
 * | neutrální šablona s tvrzením termínu, který není domluvený (nebo je cizí) | odmítnuto, zákazníkovi nic |
 * | neutrální šablona o přijetí zprávy | zpráva odejde bez ptaní |
 * | dvě volání v jedné odpovědi | druhé odmítnuto bránou, odejde jedna zpráva |
 * | volný text bez `template_id` | odmítnuto bránou, zákazníkovi nic, krok tahu |
 * | „mluvím jen já“ | odmítnuto, `ask_for_decision` projde |
 * | stejná šablona témuž zákazníkovi podruhé téhož dne | odmítnuto |
 * | slibující šablona | z myšlení zatím neodejde (část 2: samostatnost po oblastech) |
 *
 * Čtvrtou zahájenou zprávu a zprávu ve 20:00 hlídá `WatcherTemplateLimitsTest`, tvrdý strop `WatcherSpendingCapTest`.
 * „Teď“ je pondělí 9. 11. 2026 10:00.
 */

uses(CleanDatabase::class);

afterEach(fn () => Turns::repairInserts());

beforeEach(function () {
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    Queue::fake([RunAssistantTurn::class]);
    RecordingOutbound::reset();
});

/** Podnět `event` nad místností `$room` a myslící tah s odpověďmi `$replies`; vrátí model tahu. @param list<Reply> $replies */
function templateTurn(Company $company, string $room, array $replies): FakeModel
{
    CompanyActions::run($company, new RecordCue('room', $room, CueKind::Event, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), (string) $company->timezone->localDate(now())));
    $model = FakeModel::swap($replies);
    Turns::run($company, $room, AssistantMode::Watcher);

    return $model;
}

/** @param list<array{kind: string, id: string}> $claims */
function templateCall(string $template, array $claims = [], string $id = 'call_send'): Reply
{
    return Reply::withToolCall(SendCustomerTemplateTool::NAME, ['template_id' => $template, 'claims' => $claims], id: $id);
}

function sceneRoom(Appointments $scene): string
{
    return (string) CompanyContext::run($scene->company->id, fn () => RoomCustomer::roomIdOfPerson($scene->customerId));
}

/** @return list<AssistantDecision> */
function templateDecisions(Company $company): array
{
    return CompanyContext::run($company->id, fn () => AssistantDecision::query()->get()->all());
}

/** @return list<Proposal> */
function templateCards(Company $company): array
{
    return CompanyContext::run($company->id, fn () => Proposal::query()->orderBy('created_at')->get()->all());
}

it('neutrální připomenutí domluveného termínu: jedna zpráva s původem assistant a oznámením AI, bez ptaní', function () {
    $scene = Appointments::scene();
    $appointment = $scene->agreed(Appointments::slot('2026-11-10 09:00'));
    $room = sceneRoom($scene);

    templateTurn($scene->company, $room, [templateCall(TomorrowConfirmTemplate::NAME, [['kind' => 'appointment', 'id' => $appointment]])]);

    [$sent] = RecordingOutbound::$sent;
    [$decision] = templateDecisions($scene->company);
    $outbound = Turns::outbound($scene->company, $room);
    expect(RecordingOutbound::$sent)->toHaveCount(1)
        ->and(RecordingOutbound::template($sent['message']))->toBe(TomorrowConfirmTemplate::NAME)
        ->and($sent['message']->initiatedBy)->toBe(InitiatedBy::Assistant)
        ->and($outbound)->toHaveCount(1)
        ->and($outbound[0]['body'])->toStartWith(AiDisclosure::text($sent['message']->persona))
        ->and($outbound[0]['body'])->toContain('s vámi počítáme')
        ->and(templateCards($scene->company))->toBe([])
        ->and($decision->kind)->toBe(DecisionKind::Acted)
        ->and($decision->proposal_id)->toBeNull();
});

/** Myslící tah, který připomene termín `$appointment`; ověří, že ho nástroj odmítl a zákazník nic nedostal. */
function refusedReminder(Appointments $scene, string $appointment): void
{
    $model = templateTurn($scene->company, sceneRoom($scene), [templateCall(TomorrowConfirmTemplate::NAME, [['kind' => 'appointment', 'id' => $appointment]]), ReplyTurns::silent()]);

    expect(ReplyTurns::results($model)[0][0])->toStartWith(sprintf(TomorrowConfirmOffer::NOT_AGREED, $appointment))
        ->and(ReplyTurns::results($model)[0][1])->toBeTrue()
        ->and(RecordingOutbound::$sent)->toBe([]);
}

it('neutrální šablona s termínem, který není domluvený termín zákazníka: odmítnuto a zákazníkovi nic', function (string $case) {
    $scene = Appointments::scene();
    $appointment = match ($case) {
        'nabídnutý' => $scene->held($scene->tradesman(), Appointments::slot('2026-11-10 09:00')),
        'cizí zákazník' => $scene->otherCustomer()->agreed(Appointments::slot('2026-11-10 09:00')),
    };

    refusedReminder($scene, $appointment);
})->with(['nabídnutý', 'cizí zákazník']);

it('neutrální šablona s domluveným termínem, který už začal: odmítnuto a zákazníkovi nic', function () {
    $scene = Appointments::scene();
    $appointment = $scene->agreed(Appointments::slot('2026-11-09 11:00'));
    $this->travelTo(Appointments::at('2026-11-09 11:30'));

    refusedReminder($scene, $appointment);
});

it('neutrální zpráva o přijetí: zákazník napsal a nic nedostal, zpráva odejde bez ptaní', function () {
    $company = Companies::create('Hájek podlahy');
    $room = ReplyTurns::room($company);

    templateTurn($company, $room, [templateCall(ReceiptConfirmationTemplate::NAME)]);

    expect(RecordingOutbound::$sent)->toHaveCount(1)
        ->and(RecordingOutbound::template(RecordingOutbound::$sent[0]['message']))->toBe(ReceiptConfirmationTemplate::NAME)
        ->and(RecordingOutbound::$sent[0]['message']->initiatedBy)->toBe(InitiatedBy::Assistant)
        ->and(templateCards($company))->toBe([])
        ->and(templateDecisions($company)[0]->kind)->toBe(DecisionKind::Acted);
});

it('zpráva o přijetí, když zákazník na svou zprávu už odpověď má: odmítnuto', function () {
    $company = Companies::create('Hájek podlahy');
    $room = ReplyTurns::room($company);
    RecordingOutbound::write($company, $room);

    $model = templateTurn($company, $room, [templateCall(ReceiptConfirmationTemplate::NAME), ReplyTurns::silent()]);

    expect([array_map(fn ($p) => $p->purpose, $model->prompts()), $model->remaining(), Turns::steps($company)])->toBe(['DEBUG']);
    expect(ReplyTurns::results($model)[0][0])->toStartWith(ReceiptConfirmationOffer::NOTHING_TO_CONFIRM)
        ->and(RecordingOutbound::$sent)->toBe([]);
});

it('dvě volání v jedné odpovědi: druhé odmítne brána a zákazník dostane jednu zprávu', function () {
    $company = Companies::create('Hájek podlahy');
    $room = ReplyTurns::room($company);
    $call = fn (string $id) => new ToolCall($id, SendCustomerTemplateTool::NAME, json_encode(['template_id' => ReceiptConfirmationTemplate::NAME, 'claims' => []], JSON_THROW_ON_ERROR));

    templateTurn($company, $room, [new Reply([$call('call_a'), $call('call_b')], StopReason::ToolCall)]);

    expect(RecordingOutbound::$sent)->toHaveCount(1)
        ->and(Turns::steps($company))->toContain('gate_decision:reject');
});

it('volný text zákazníkovi bez template_id: brána ho odmítne, zákazník nic a v tahu je krok', function () {
    $company = Companies::create('Hájek podlahy');
    $room = ReplyTurns::room($company);

    $model = templateTurn($company, $room, [Reply::withToolCall(SendCustomerTemplateTool::NAME, ['text' => 'Dobrý den, opravu zvládneme ve čtvrtek.'], id: 'call_free'), ReplyTurns::silent()]);

    expect(ReplyTurns::results($model)[0][0])->toStartWith(ToolInputStep::INVALID_INPUT)
        ->and(ReplyTurns::results($model)[0][1])->toBeTrue()
        ->and(Turns::steps($company))->toContain('gate_decision:reject')
        ->and(RecordingOutbound::$sent)->toBe([])
        ->and(Turns::outbound($company, $room))->toBe([]);
});

it('člověk v režimu „mluvím jen já“: šablona odmítnutá, otázka řemeslníkovi projde', function () {
    $company = Companies::create('Hájek podlahy');
    $room = ReplyTurns::room($company);
    Outbound::silent($company, (string) Outbound::roomPerson($company, $room));

    $model = templateTurn($company, $room, [
        templateCall(ReceiptConfirmationTemplate::NAME),
        Reply::withToolCall(AskForDecisionTool::NAME, ['topic_kind' => 'other', 'question' => 'Zákazník čeká na odpověď, ozveš se mu?'], id: 'call_ask'),
        Reply::withText('Zeptala jsem se.'),
    ]);

    expect(ReplyTurns::results($model)[0][0])->toStartWith(SendCustomerTemplateTool::SILENT)
        ->and(ReplyTurns::results($model)[0][1])->toBeTrue()
        ->and(ReplyTurns::results($model)[1][0])->toStartWith(AskForDecisionTool::ASKED)
        ->and(array_map(fn (Proposal $card) => $card->type, templateCards($company)))->toBe(['question'])
        ->and(RecordingOutbound::$sent)->toBe([]);
});

it('stejná šablona témuž zákazníkovi podruhé téhož dne: odmítnuto, druhý den projde', function () {
    $scene = Appointments::scene();
    $appointment = $scene->agreed(Appointments::slot('2026-11-11 09:00'));
    $room = sceneRoom($scene);
    $call = fn (string $id) => templateCall(TomorrowConfirmTemplate::NAME, [['kind' => 'appointment', 'id' => $appointment]], $id);

    templateTurn($scene->company, $room, [$call('call_first')]);
    $again = templateTurn($scene->company, $room, [$call('call_again'), ReplyTurns::silent()]);
    $this->travelTo(Appointments::at('2026-11-10 10:00'));
    templateTurn($scene->company, $room, [$call('call_next_day')]);

    expect([array_map(fn ($p) => $p->purpose, $again->prompts()), $again->remaining(), Turns::steps($scene->company)])->toBe(['DEBUG']);
    expect(ReplyTurns::results($again)[0][0])->toStartWith(sprintf(SendCustomerTemplateTool::SAME_TODAY, TomorrowConfirmTemplate::NAME))
        ->and(RecordingOutbound::$sent)->toHaveCount(2);
});

it('šablona mimo katalog myšlení (slibující, předání) neodejde', function (string $template) {
    $company = Companies::create('Hájek podlahy');
    $room = ReplyTurns::room($company);

    $model = templateTurn($company, $room, [templateCall($template), ReplyTurns::silent()]);

    expect(ReplyTurns::results($model)[0][1])->toBeTrue()
        ->and(RecordingOutbound::$sent)->toBe([]);
})->with(['appointment_confirmed', 'handoff', 'principal_will_reply', 'reply_pending']);
