<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Appointments\Waiting\StillConfirmingTemplate;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurns;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Guards\TemplateGuards;
use App\Domain\Assistant\Tools\SendCustomerTemplate\SendCustomerTemplateTool;
use App\Domain\Assistant\Tools\SendCustomerTemplate\TemplateDraft;
use App\Domain\Company\Company;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\Commands\CustomerReply\Contents\Template\TemplateReply;
use App\Domain\Proposals\Commands\CustomerReply\CustomerReplyCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\Outbound\ApprovedReply;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Steps\AssistantStep;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\ReminderOffer;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Outbound\ReminderTemplate;
use Tests\Support\Proposals;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Rooms\RecordingOutbound;

/*
 * Karta „navrhni“ se zprávou ze šablony z myšlení (#227 část 2c): slibující šablona bez povolené oblasti nezůstane
 * jen u otázky, řemeslník dostane kartu `customer_reply` s textem zprávy (obsah `template`, původ `tradesman`).
 * Po schválení se tvrzení ověří znovu ({@see TemplateDraft}); zpráva odejde, jen když z aktuálních hodnot vyjde stejně.
 * Šev 3 s fake modelem nad podnětem; povolení oblasti dává `GrantedAreas` místo samostatnosti (#58). Slibující šablona
 * je „ozvu se do …“ k termínu, který si zákazník podržel a čeká na řemeslníka.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | slibující šablona bez povolení, tah nad místností | karta `customer_reply` nad místností s textem šablony, zákazníkovi nic |
 * | slibující šablona bez povolení, tah nad zakázkou | karta nad místností zákazníka zakázky |
 * | upomínka (oblast `messages`, testovací nabídka do #53) bez povolení | karta `customer_reply` s původem `tradesman` |
 * | karta schválená, tvrzení platí | zpráva s textem z karty, původ `tradesman`: odejde hned (zakladatel 23. 12. 2026) |
 * | po schválené kartě táž šablona téhož dne | zpráva nese šablonu a vstup zákazníka, druhá odmítnutá (`SAME_TODAY`) |
 * | termín se mezi kartou a schválením potvrdil | `claims_changed`, „neprovedeno“ s důvodem, zákazníkovi nic |
 * | volný text bez šablony z myšlení | dál odmítnutý nástrojem (`WatcherTemplateMessagesTest`, změní #1281) |
 * | karta `customer_reply` s původem `assistant` a napsaným textem | validace ji nevyloučí (pro #1281) |
 *
 * „Teď“ je pondělí 9. 11. 2026 10:00.
 */

uses(CleanDatabase::class);

afterEach(fn () => Turns::repairInserts());

beforeEach(function () {
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    Queue::fake([RunAssistantTurn::class]);
    RecordingOutbound::reset();
    GrantedAreas::install();
});

/**
 * Zákazník si podržel termín a myslící tah nad `$subject` (místnost, nebo zakázka) mu pošle „ozvu se do …“ k němu.
 * Vrátí scénu, ID termínu, místnost zákazníka a karty z tahu.
 *
 * @return array{Appointments, string, string, list<Proposal>}
 */
function templateCardTurn(string $subject = 'room'): array
{
    $scene = Appointments::scene();
    $appointment = $scene->held($scene->customer(), Appointments::slot('2026-11-11 09:00'));
    $room = (string) CompanyContext::run($scene->company->id, fn () => RoomCustomer::roomIdOfPerson($scene->customerId));
    $id = $subject === 'room' ? $room : $scene->jobId;
    if ($subject === 'room') {
        templateCardCall($scene->company, $room, $appointment);
    } else {
        CompanyActions::run($scene->company, new RecordCue($subject, $id, CueKind::Event, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), '2026-11-09'));
        FakeModel::swap([Reply::withToolCall(SendCustomerTemplateTool::NAME, ['template_id' => StillConfirmingTemplate::NAME, 'claims' => [['kind' => 'appointment', 'id' => $appointment]]], id: 'call_card'), ReplyTurns::silent()]);
        app(AssistantTurns::class)->run($scene->company->id, $subject, $id, AssistantMode::Watcher);
    }
    $cards = CompanyContext::run($scene->company->id, fn () => Proposal::query()->whereNotNull('turn_id')->where('type', 'approval')->get()->all());

    return [$scene, $appointment, $room, $cards];
}

/** Myslící tah nad místností `$room`, který zavolá „ozvu se do …“ k termínu `$appointment` a pak mlčí; vrátí model. */
function templateCardCall(Company $company, string $room, string $appointment): FakeModel
{
    CompanyActions::run($company, new RecordCue('room', $room, CueKind::Event, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), '2026-11-09'));
    $model = FakeModel::swap([Reply::withToolCall(SendCustomerTemplateTool::NAME, ['template_id' => StillConfirmingTemplate::NAME, 'claims' => [['kind' => 'appointment', 'id' => $appointment]]], id: 'call_card'), ReplyTurns::silent()]);
    app(AssistantTurns::class)->run($company->id, 'room', $room, AssistantMode::Watcher);

    return $model;
}

/** Schválí kartu `$card` a nechá doběhnout konzumenty. */
function templateCardApprove(Company $company, string $card): void
{
    Proposals::answer($company, Proposals::tradesman($company), $card, ['decision' => 'approve']);
    do {
        $processed = app(EventConsumers::class)->run();
    } while ($processed > 0);
}

/** @return list<array<string, mixed>> schválené odpovědi, které odešly zákazníkovi, s původem */
function templateCardSent(): array
{
    $approved = array_filter(RecordingOutbound::$sent, fn (array $sent) => $sent['message']->content instanceof ApprovedReply);

    return array_values(array_map(fn (array $sent) => [...$sent['message']->content->reply, 'origin' => $sent['message']->initiatedBy], $approved));
}

it('slibující šablona bez povolení: karta s textem zprávy nad místností, zákazníkovi nic', function () {
    [, $appointment, $room, $cards] = templateCardTurn();

    expect($cards)->toHaveCount(1);
    $payload = $cards[0]->payload;
    $input = $payload['command']['input'];
    expect($cards[0]->subject_type)->toBe('room')
        ->and($cards[0]->subject_id)->toBe($room)
        ->and($payload['text'])->toBe(SendCustomerTemplateTool::CARD[0])
        ->and($payload['command']['type'])->toBe(CustomerReplyCommand::NAME)
        ->and($input['content'])->toBe(TemplateReply::NAME)
        ->and($input['initiated_by'])->toBe(InitiatedBy::Tradesman->value)
        ->and($input['reply_to_input_id'])->toBeNull()
        ->and($input['reply']['template'])->toBe(StillConfirmingTemplate::NAME)
        ->and($input['reply']['ids'])->toBe(['appointment' => $appointment])
        ->and($input['reply']['text'])->toContain('ve středu 11. listopadu v 9:00')
        ->and(RecordingOutbound::$sent)->toBe([]);
});

it('tah nad zakázkou: karta je nad místností zákazníka zakázky', function () {
    [, , $room, $cards] = templateCardTurn('job');

    expect(array_map(fn (Proposal $card) => [$card->subject_type, $card->subject_id], $cards))->toBe([['room', $room]])
        ->and(RecordingOutbound::$sent)->toBe([]);
});

it('schválená karta: zákazník dostane text z karty s původem tradesman', function () {
    [$scene, , , [$card]] = templateCardTurn();

    templateCardApprove($scene->company, $card->id);

    expect(Proposals::load($scene->company, $card->id)->outcome)->toBe(SettlementOutcome::Approved)
        ->and(templateCardSent())->toBe([[...$card->payload['command']['input']['reply'], 'origin' => InitiatedBy::Tradesman]]);
});

it('po schválené kartě nese zpráva šablonu: táž šablona téhož dne z myšlení neodejde', function () {
    // Skutečná fronta odchozích zpráv: vstup zákazníka u zprávy (`reply_to_id`) doplňuje ona, záznam testu ne.
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    [$scene, $appointment, $room, [$card]] = templateCardTurn();
    templateCardApprove($scene->company, $card->id);
    $sent = CompanyContext::run($scene->company->id, fn () => RoomMessage::query()->where('room_id', $room)->where('template', StillConfirmingTemplate::NAME)->get()->all());

    $model = templateCardCall($scene->company, $room, $appointment);
    $lastInput = CompanyContext::run($scene->company->id, fn () => RoomMessage::query()->where('room_id', $room)->where('direction', MessageDirection::Inbound)->latest('id')->value('id'));

    // Šablona a vstup zákazníka u zprávy jsou to, podle čeho pojistky šablon (stejná šablona za den, už poslaná) hledají.
    expect(array_map(fn (RoomMessage $message) => [$message->initiated_by, $message->reply_to_id], $sent))->toBe([[InitiatedBy::Tradesman, $lastInput]])
        ->and(ReplyTurns::results($model)[0][0])->toStartWith(sprintf(TemplateGuards::QUEUED, StillConfirmingTemplate::NAME))
        ->and(CompanyContext::run($scene->company->id, fn () => Proposal::query()->where('type', 'approval')->whereNotNull('turn_id')->count()))->toBe(1);
});

it('termín se mezi kartou a schválením potvrdil: zpráva neodejde a návrh skončí s důvodem', function () {
    [$scene, $appointment, , [$card]] = templateCardTurn();
    expect($scene->confirm($scene->tradesman(), $appointment)->ok())->toBeTrue();

    templateCardApprove($scene->company, $card->id);
    $settled = CompanyContext::run($scene->company->id, fn () => AssistantStep::query()->where('proposal_id', $card->id)->where('kind', 'discarded')->first());

    expect(Proposals::load($scene->company, $card->id)->outcome)->toBe(SettlementOutcome::Failed)
        ->and($settled?->result['reason'])->toBe(TemplateDraft::CHANGED)
        ->and(templateCardSent())->toBe([]);
});

it('upomínka bez povolení oblasti zpráv: karta s odloženou odpovědí s původem tradesman', function () {
    ReminderOffer::register();
    $scene = Appointments::scene();
    $room = (string) CompanyContext::run($scene->company->id, fn () => RoomCustomer::roomIdOfPerson($scene->customerId));
    CompanyActions::run($scene->company, new RecordCue('room', $room, CueKind::Event, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), '2026-11-09'));
    FakeModel::swap([Reply::withToolCall(SendCustomerTemplateTool::NAME, ['template_id' => ReminderTemplate::NAME, 'claims' => []], id: 'call_reminder'), ReplyTurns::silent()]);

    app(AssistantTurns::class)->run($scene->company->id, 'room', $room, AssistantMode::Watcher);
    $cards = CompanyContext::run($scene->company->id, fn () => Proposal::query()->whereNotNull('turn_id')->where('type', 'approval')->get()->all());

    expect($cards)->toHaveCount(1)
        ->and($cards[0]->payload['command']['input'])->toMatchArray([
            'initiated_by' => InitiatedBy::Tradesman->value,
            'content' => TemplateReply::NAME,
            'reply' => ['text' => 'Připomínám nabídku na podlahu.', 'template' => ReminderTemplate::NAME, 'ids' => []],
        ])
        ->and(RecordingOutbound::$sent)->toBe([]);
});

it('karta s původem assistant a napsaným textem bez šablony projde validací (pro #1281)', function () {
    $scene = Appointments::scene();
    $room = (string) CompanyContext::run($scene->company->id, fn () => RoomCustomer::roomIdOfPerson($scene->customerId));
    $call = CustomerReplyCommand::call(InitiatedBy::Assistant, ['text' => 'Dobrý den, jak to vypadá s podlahou?'], null);

    CompanyContext::run($scene->company->id, fn () => app(CustomerReplyCommand::class)->validate($call->input, new SubjectRef('room', $room)));

    expect($call->input)->not->toHaveKey('content');
});
