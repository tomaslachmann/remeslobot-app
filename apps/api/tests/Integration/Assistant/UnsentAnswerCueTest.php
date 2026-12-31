<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\FollowUp\LeftWaiting\PrincipalWillReplyTemplate;
use App\Domain\Assistant\Modes\Watcher\Cues\CueStatus;
use App\Domain\Assistant\Replies\HandoffTemplate;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Tools\AskForDecision\AskForDecisionTool;
use App\Domain\Assistant\Tools\RevisitAt\RevisitAtTool;
use App\Domain\Assistant\Tools\WriteCustomer\WriteCustomerTool;
use App\Domain\Events\CueSubject;
use App\Domain\Jobs\JobCustomerRoom;
use App\Domain\Proposals\Actions\AnswerCardBySentence;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\TurnKey;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\CheckedReply;
use App\Domain\Rooms\Outbound\CustomerOutbox;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\Outbound\Templates\MessageTemplates;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\CardAnswers;
use Tests\Support\Assistant\Dossiers;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanySpends;
use Tests\Support\Conversation\CustomerReplyCards;
use Tests\Support\Outbound;
use Tests\Support\Proposals;
use Tests\Support\Proposals\SendAt;
use Tests\Support\Rules;

/*
 * Zákazník čeká a řemeslník po „ne“ na kartě s odpovědí mlčí (#1819, zakladatel 25. 12. 2026, případ 4): Hlídač se k tomu
 * vrátí po čase, zeptá se řemeslníka a zákazníkovi napíše, že to ověřuje. Šev 3 s konzumenty a plánovačem podnětů.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | „ne“ na odpověď zákazníkovi, ťuknutím i větou v rozhovoru | podnět nad místností počká hodinu od vyřízení, pak ho vezme myšlení |
 * | „ne“ větou na zprávu, kterou začal řemeslník | podnět nevznikne: reaguje jen tah řemeslníka |
 * | odmítnutá žádost o termín, na kterou se zeptalo myšlení | stráž ji neodkládá: karta zprávu zákazníkovi nenese |
 * | měkký strop útraty | podnět odčeká dávku a pak zbytek hodiny |
 * | zákazník mezitím odpověď dostal | podnět se nezahodí, Hlídač ve složce vidí, že zákazník nečeká |
 * | schválená odpověď (ťuknutím i větou), jejíž příkaz neprošel | totéž jako po „ne“: podnět po hodině; věta je ve složce v `said` |
 * | zákazník čeká dál | myšlení se zeptá řemeslníka a v témže tahu napíše zákazníkovi |
 * | podnět dozraje večer mimo okno zpráv | myšlení se zeptá řemeslníka, zákazníkovi nic nezařadí a vrátí se, až okno začne |
 * | podnět dozraje nebo přijde na řadu v noci (22–6) | nikoho nebudí, myšlení ho vezme v 6:00 |
 * | po „ne“ odešla šablona „ozve se vám sám“ | zákazník ve složce nečeká a dostal jedinou zprávu |
 */

uses(CleanDatabase::class);

const UNSENT_CUE_REPLY = 'Podlaha vyjde zhruba na 30 tisíc.';
const UNSENT_CUE_CHECKING = 'Vaši cenu ještě ověřuji a ozvu se vám.';

beforeEach(function () {
    Proposals::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    TradesmanTurns::install();
    Outbound::registerTestModules();
    Outbound::at('2026-11-09 10:00');
    Queue::fake();
    $this->scene = Appointments::scene();
    Rules::messagesDefault($this->scene->company);
    CustomerReplyCards::drain();
});

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

/** @return array{card: string, room: string, input: string} karta s odpovědí na dotaz zákazníka */
function unsentCueCard(Appointments $scene, ?string $dictatedBy = null): array
{
    return CustomerReplyCards::raised($scene->company, 'Kolik by stála podlaha v obýváku?', UNSENT_CUE_REPLY, dictatedBy: $dictatedBy);
}

/** Řemeslník na kartu odpoví větou v rozhovoru a tah na výsledek čeká (`answer_card`). */
function unsentCueBySentence(Appointments $scene, string $card, string $decision = 'decline', string $said = 'Tohle jí neposílej.'): void
{
    $answered = app(Actions::class)->run(Actor::assistantFor($scene->company->id, $scene->workerId), new AnswerCardBySentence($card, SendAt::tapped($scene->company, $card, ['decision' => $decision]), $said, $said, awaitedInTurn: true), (string) Str::uuid7());
    expect($answered->ok())->toBeTrue();
    Turns::drainEvents();
}

/** @return list<string> otázky řemeslníkovi */
function unsentCueQuestions(Appointments $scene): array
{
    return CompanyContext::run($scene->company->id, fn () => array_values(Proposal::query()->where('type', 'question')->orderBy('created_at')->get()->map(fn (Proposal $card) => (string) $card->payload['text'])->all()));
}

/** Plánovač podnětů v čase `$at`; vrátí místnosti, nad kterými je od začátku testu ve frontě myšlení (porada firmy se nepočítá). @return list<string> */
function unsentCueThoughtsAt(string $at): array
{
    Outbound::at($at);
    test()->artisan('assistant:cues')->assertSuccessful();

    return Queue::pushed(RunAssistantTurn::class, fn (RunAssistantTurn $job) => $job->mode === AssistantMode::Watcher && $job->subjectType === CueSubject::ROOM)
        ->map(fn (RunAssistantTurn $job) => $job->subjectId)->values()->all();
}

/** Šablona předání z tahu karty: zákazník ví, že se řemeslník ozve, a kód mu po „ne“ šablonu neposílá. @param array{card: string, room: string, input: string} $reply */
function unsentCueHandedOver(Appointments $scene, array $reply): void
{
    $turn = (string) Proposals::load($scene->company, $reply['card'])->turn_id;
    $message = CompanyContext::run($scene->company->id, fn () => app(MessageTemplates::class)->render(HandoffTemplate::NAME));
    expect(app(CustomerOutbox::class)->send($scene->assistant(), $reply['room'], $message, InitiatedBy::Reply, null, TurnKey::handoff($turn), $reply['input'])->ok())->toBeTrue();
}

/** @return list<string|null> šablony odchozích zpráv místnosti, `null` u vlastního textu */
function unsentCueTemplates(Appointments $scene, string $room): array
{
    return array_values(array_map(fn (RoomMessage $message) => $message->template, Outbound::outgoing($scene->company, $room)));
}

it('„ne“ na odpověď zákazníkovi: podnět počká hodinu od vyřízení a pak ho vezme myšlení', function (Closure $decline) {
    $reply = unsentCueCard($this->scene);
    $decline($this->scene, $reply['card']);
    $cue = Proposals::settledCue($this->scene->company, $reply['card']);

    expect($cue?->only(['subject_type', 'subject_id', 'status']))->toBe(['subject_type' => 'room', 'subject_id' => $reply['room'], 'status' => CueStatus::Pending])
        ->and($cue?->due_at->equalTo(Appointments::at('2026-11-09 11:00')))->toBeTrue()
        ->and(unsentCueThoughtsAt('2026-11-09 10:59'))->toBe([])
        ->and(unsentCueThoughtsAt('2026-11-09 11:01'))->toBe([$reply['room']]);

    FakeModel::swap([ReplyTurns::silent()]);
    Turns::run($this->scene->company, $reply['room'], AssistantMode::Watcher);
    expect(Proposals::settledCue($this->scene->company, $reply['card'])?->status)->toBe(CueStatus::Thought);
})->with([
    'ťuknutím' => [fn (Appointments $scene, string $card) => CardAnswers::answer($scene, $card, ['decision' => 'decline'])],
    'větou, na kterou čeká tah řemeslníka' => [fn (Appointments $scene, string $card) => unsentCueBySentence($scene, $card)],
]);

it('schválená odpověď, jejíž příkaz neprošel: podnět přijde po hodině jako po „ne“ a složka nese, co k ní řekl', function (Closure $approve, ?string $said) {
    // Cena, kterou ceník mezitím nemá: schválení ji ověří znovu a zpráva neodejde.
    $claim = ['kind' => 'price', 'price_item_id' => (string) Str::uuid7(), 'quantity' => 12];
    $reply = CustomerReplyCards::raised($this->scene->company, 'Kolik by stála podlaha v obýváku?', UNSENT_CUE_REPLY, claims: [$claim]);
    $approve($this->scene, $reply['card']);

    expect(Proposals::load($this->scene->company, $reply['card'])->outcome)->toBe(SettlementOutcome::Failed)
        ->and(unsentCueThoughtsAt('2026-11-09 10:59'))->toBe([])
        ->and(unsentCueThoughtsAt('2026-11-09 11:01'))->toBe([$reply['room']]);
    $shown = array_column(Dossiers::of($this->scene->company, CueSubject::ROOM, $reply['room'])['settled_cards'], null, 'id')[$reply['card']] ?? [];
    expect($shown['result'] ?? null)->toBe('failed')
        ->and($shown['said'] ?? null)->toBe($said);
})->with([
    'ťuknutím' => [fn (Appointments $scene, string $card) => CardAnswers::answer($scene, $card, ['decision' => 'approve']), null],
    'větou' => [fn (Appointments $scene, string $card) => unsentCueBySentence($scene, $card, 'approve', 'Ano, pošli to.'), 'Ano, pošli to.'],
]);

it('„ne“ větou na zprávu, kterou začal řemeslník: podnět nevznikne, reaguje jen jeho tah', function () {
    $reply = unsentCueCard($this->scene, $this->scene->workerId);
    unsentCueBySentence($this->scene, $reply['card']);

    expect(Proposals::load($this->scene->company, $reply['card'])->settled_at)->not->toBeNull()
        ->and(Proposals::settledCue($this->scene->company, $reply['card']))->toBeNull();
});

it('odmítnutá žádost o termín zprávu zákazníkovi nenese: podnět z ní se neodkládá', function () {
    $scene = $this->scene;
    $room = (string) CompanyContext::run($scene->company->id, fn () => JobCustomerRoom::of($scene->jobId));
    $appointment = $scene->held($scene->assistant(), Appointments::slot('2026-11-12 09:00'));
    $payload = ['kind' => 'appointment_request', 'appointment_id' => $appointment, 'version' => CompanyContext::run($scene->company->id, fn () => $scene->load($appointment)->version)];
    $card = Proposals::id(Proposals::send($scene->company, Proposals::make('question', $payload, $room, turnId: Turns::finished($scene->company, AssistantMode::Watcher, $room))));
    CustomerReplyCards::drain();
    CardAnswers::answer($scene, $card, ['option' => 'decline']);
    $cue = Proposals::settledCue($scene->company, $card);

    expect($cue?->only(['subject_id', 'batched_at']))->toBe(['subject_id' => $room, 'batched_at' => null]);
});

it('měkký strop: podnět odčeká dávku a pak ještě zbytek hodiny od vyřízení', function () {
    $reply = unsentCueCard($this->scene);
    CompanySpends::spentToday($this->scene->company, 100);
    CardAnswers::answer($this->scene, $reply['card'], ['decision' => 'decline']);

    expect(unsentCueThoughtsAt('2026-11-09 10:31'))->toBe([])
        ->and(unsentCueThoughtsAt('2026-11-09 10:59'))->toBe([])
        ->and(unsentCueThoughtsAt('2026-11-09 11:01'))->toBe([$reply['room']]);
});

it('zákazník mezitím odpověď dostal: podnět zůstane a Hlídač ve složce vidí, že zákazník nečeká', function () {
    $reply = unsentCueCard($this->scene);
    unsentCueHandedOver($this->scene, $reply);
    Outbound::at('2026-11-09 10:05');
    CardAnswers::answer($this->scene, $reply['card'], ['decision' => 'decline']);
    Outbound::at('2026-11-09 10:20');
    expect(app(CustomerOutbox::class)->send($this->scene->assistant(), $reply['room'], new CheckedReply('Cenu vám řekneme po zaměření.'), InitiatedBy::Reply, null, 'test:answered', $reply['input'])->ok())->toBeTrue();

    expect(unsentCueThoughtsAt('2026-11-09 11:06'))->toBe([$reply['room']])
        ->and(array_column(Dossiers::of($this->scene->company, CueSubject::ROOM, $reply['room'])['settled_cards'], 'customer_waiting', 'id')[$reply['card']] ?? null)->toBeFalse();
});

it('zákazník pořád čeká: myšlení se zeptá řemeslníka a v témže tahu napíše zákazníkovi', function () {
    $reply = unsentCueCard($this->scene);
    unsentCueHandedOver($this->scene, $reply);
    Outbound::at('2026-11-09 10:05');
    CardAnswers::answer($this->scene, $reply['card'], ['decision' => 'decline']);
    expect(unsentCueTemplates($this->scene, $reply['room']))->toBe([HandoffTemplate::NAME])
        ->and(unsentCueThoughtsAt('2026-11-09 11:06'))->toBe([$reply['room']])
        ->and(array_column(Dossiers::of($this->scene->company, CueSubject::ROOM, $reply['room'])['settled_cards'], null, 'id')[$reply['card']] ?? [])->toMatchArray(['customer_waiting' => true, 'customer_waiting_since' => '2026-11-09T10:00:00+01:00']);

    $reminder = 'Pan Novák od 10:00 čeká na cenu podlahy. Co mu mám napsat?';
    FakeModel::swap([
        Reply::withToolCall(AskForDecisionTool::NAME, ['topic_kind' => 'other', 'question' => $reminder], id: 'call_ask'),
        Reply::withToolCall(WriteCustomerTool::NAME, ['text' => UNSENT_CUE_CHECKING, 'topic' => 'messages'], id: 'call_write'),
        ReplyTurns::checkPasses(),
    ]);
    Turns::run($this->scene->company, $reply['room'], AssistantMode::Watcher);

    expect(unsentCueQuestions($this->scene))->toBe([$reminder])
        ->and(array_map(fn (RoomMessage $message) => $message->body, Outbound::outgoing($this->scene->company, $reply['room'])))->toContain(UNSENT_CUE_CHECKING)
        ->and(unsentCueTemplates($this->scene, $reply['room']))->toBe([HandoffTemplate::NAME, null]);
});

it('večer mimo okno zpráv: myšlení se zeptá řemeslníka, zákazníkovi nic nezařadí a ráno se k němu vrátí', function () {
    $reply = unsentCueCard($this->scene);
    unsentCueHandedOver($this->scene, $reply);
    Outbound::at('2026-11-09 20:30');
    CardAnswers::answer($this->scene, $reply['card'], ['decision' => 'decline']);
    expect(unsentCueThoughtsAt('2026-11-09 21:31'))->toBe([$reply['room']]);

    $question = 'Pan Novák od 10:00 čeká na cenu podlahy. Co mu mám napsat?';
    FakeModel::swap([
        Reply::withToolCall(AskForDecisionTool::NAME, ['topic_kind' => 'other', 'question' => $question], id: 'call_ask'),
        Reply::withToolCall(RevisitAtTool::NAME, ['when' => '2026-11-10T08:00:00+01:00', 'reason' => 'waiting_for_tradesman'], id: 'call_revisit'),
    ]);
    Turns::run($this->scene->company, $reply['room'], AssistantMode::Watcher);

    expect(unsentCueQuestions($this->scene))->toBe([$question])
        ->and(unsentCueTemplates($this->scene, $reply['room']))->toBe([HandoffTemplate::NAME])
        ->and(unsentCueThoughtsAt('2026-11-10 07:59'))->toBe([$reply['room']])
        ->and(unsentCueThoughtsAt('2026-11-10 08:01'))->toBe([$reply['room'], $reply['room']]);
});

it('v noci podnět řemeslníka nebudí a vezme ho až ráno v 6:00', function (string $declinedAt, string $atNight) {
    $reply = unsentCueCard($this->scene);
    Outbound::at($declinedAt);
    CardAnswers::answer($this->scene, $reply['card'], ['decision' => 'decline']);

    expect(unsentCueThoughtsAt($atNight))->toBe([])
        ->and(unsentCueThoughtsAt('2026-11-10 05:59'))->toBe([])
        ->and(unsentCueThoughtsAt('2026-11-10 06:01'))->toBe([$reply['room']]);
})->with([
    '„ne“ ve 23:30, hodina uplyne po půlnoci' => ['2026-11-09 23:30', '2026-11-10 00:31'],
    '„ne“ ve 21:30, hodina uplyne ve 22:30' => ['2026-11-09 21:30', '2026-11-09 22:31'],
]);

it('podnět dozrálý před nocí, na který přijde řada až v noci, počká na ráno', function () {
    $reply = unsentCueCard($this->scene);
    Outbound::at('2026-11-09 20:55');
    CardAnswers::answer($this->scene, $reply['card'], ['decision' => 'decline']);
    // Plánovač ho zařadil těsně před nocí, tah ale začne až po 22:00.
    expect(unsentCueThoughtsAt('2026-11-09 21:56'))->toBe([$reply['room']]);
    Outbound::at('2026-11-09 22:05');
    FakeModel::swap([]);
    Turns::run($this->scene->company, $reply['room'], AssistantMode::Watcher);

    $cue = Proposals::settledCue($this->scene->company, $reply['card']);
    expect($cue?->status)->toBe(CueStatus::Pending)
        ->and($cue?->due_at->equalTo(Appointments::at('2026-11-10 06:00')))->toBeTrue()
        ->and(unsentCueQuestions($this->scene))->toBe([]);
});

it('po „ne“ odešla šablona „ozve se vám sám“: zákazník má jedinou zprávu a ve složce nečeká', function () {
    $reply = unsentCueCard($this->scene);
    CardAnswers::answer($this->scene, $reply['card'], ['decision' => 'decline']);
    unsentCueThoughtsAt('2026-11-09 11:01');

    expect(unsentCueTemplates($this->scene, $reply['room']))->toBe([PrincipalWillReplyTemplate::NAME])
        ->and(array_column(Dossiers::of($this->scene->company, CueSubject::ROOM, $reply['room'])['settled_cards'], 'customer_waiting', 'id')[$reply['card']] ?? null)->toBeFalse();
});
