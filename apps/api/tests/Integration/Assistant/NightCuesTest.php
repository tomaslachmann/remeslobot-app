<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\InvocationKeys;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Appointments\Actions\ReleaseAppointment;
use App\Domain\Appointments\Events\AppointmentCancelled;
use App\Domain\Appointments\Events\AppointmentReleased;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\TakeCues;
use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Modes\Watcher\Cues\CueStatus;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Tools\AskForDecision\AskForDecisionTool;
use App\Domain\Assistant\Tools\NotifyTradesman\NotifyTradesmanTool;
use App\Domain\Assistant\Tools\RecordAbsence\RecordAbsenceTool;
use App\Domain\Assistant\Tools\WriteCustomer\WriteCustomerTool;
use App\Domain\Calendar\Events\AbsenceRecorded;
use App\Domain\Conversation\ConversationEntry;
use App\Domain\Documents\Events\PaymentRecorded;
use App\Domain\Events\CueSubject;
use App\Domain\Events\EventCause;
use App\Domain\Events\EventLog;
use App\Domain\Jobs\JobCustomerRoom;
use App\Domain\Proposals\CardConversation;
use App\Domain\Proposals\Commands\RecordPayment\RecordPaymentCommand;
use App\Domain\Proposals\Events\ProposalSettled;
use App\Domain\Proposals\Events\ProposalWithdrawn;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Proposals as DomainProposals;
use App\Domain\Proposals\TurnKey;
use App\Domain\Proposals\Types\Answer;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\Actions\UndoMessage;
use App\Domain\Rooms\Outbound\Events\MessageStatusChanged;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Scheduling\ActivityPlanner;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use App\Support\Tenancy\UserContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Actions\IssueDocumentContent;
use Tests\Support\Appointments;
use Tests\Support\Assistant\CardAnswers;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Conversation\CustomerReplyCards;
use Tests\Support\Conversations;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Outbound;
use Tests\Support\Outbound\ReminderTemplate;
use Tests\Support\Proposals;
use Tests\Support\Rooms;
use Tests\Support\Rules;
use Tests\Support\Scheduling\ActivityRuns;

/*
 * V noci (22:00–06:00 času firmy) řemeslníkovi od Hlídače nepřijde nic, co není odpovědí na jeho vlastní čin (#2472,
 * zakladatel 26. 12. 2026: „Ano, všechny do rána (Doporučeno)“; #2480, odpověď ve 23:00: „Vyřídit hned“; #2497, vlastní změna v aplikaci,
 * a #2504, pokyn v rozhovoru: „Hned, do hodiny (Recommended)“). Drží to kód: model v testech pokyn poruší a ptá se vždycky. Šev 3 s konzumenty a plánovačem.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | zákazník napíše ve 2:01, model by se hned zeptal a poslal oznámení | v noci nic, v 6:00 jeden tah, otázka i oznámení jednou |
 * | „ne“ na kartě ve 23:30 a zpráva téhož zákazníka ve 2:00 | ráno oba podněty vezme jeden tah, nic se neztratí |
 * | krok Báry z tahu zákazníka v 5:30 | čeká do 6:00 a pak zbytek své hodiny |
 * | událost, časovač i „podívej se znovu“ | 21:59:59 projde, 22:00 a 5:59:59 čeká, 6:00 projde |
 * | firma v jiném pásmu | hranice je její 22:00 |
 * | řemeslník ve 23:00 odpoví na otázku Hlídače | tah hned, i s další otázkou; zákazníkovi v noci nic neodejde |
 * | kartu rozhodl řemeslník | podnět projde hodinu od rozhodnutí, pak čeká na ráno |
 * | za řemeslníka odpověděla dohoda, kartu stáhla Bára nebo zákazník | čeká na ráno |
 * | řemeslník kartu v noci zrušil | projde |
 * | „Uvolnit“ na kartě ve 23:00 | podnět z uvolnění projde; když za něj kartu vyřídila dohoda, čeká na ráno |
 * | člen firmy ve 23:00 sám uvolní termín v aplikaci mimo kartu | podnět projde hodinu od úkonu, pak čeká na ráno |
 * | tentýž úkon Báry za člena bez tahu, Báry samotné, kódu za řemeslníka nebo systému; zákazník termín zruší | čeká na ráno |
 * | tentýž úkon Báry na pokyn v rozhovoru (klíč nese tah rozhovoru, nebo jeho zprávu) | podnět projde hodinu od pokynu, pak čeká na ráno |
 * | tentýž úkon Báry za téhož člena z myšlení, tahu zákazníka, telefonu, diktátu nebo hledání | čeká na ráno |
 * | Bára pokyn vykoná pozdě (výpadek), nebo tah mezitím vzal další zprávu | hodina běží od pokynu, nejpozději od úkonu |
 * | dva pokyny za noc | každý má svou hodinu |
 * | kartu založil pokyn v rozhovoru a schválila ji dohoda | projde; karta z myšlení schválená dohodou čeká |
 * | výsledek karty přijde do rozhovoru až po výpadku workeru | hodina běží od odpovědi na kartu, ne od výsledku |
 * | kartu za něj vyřídila Bára, dohodou nebo podle jeho věty | hodina běží od jeho slov, ne od zápisu odpovědi |
 * | kartu z pokynu v rozhovoru stáhla Bára | čeká na ráno |
 * | kartu platby schválil sám, z rozhovoru i z myšlení | podnět ze zapsané platby projde hodinu od schválení |
 * | ve 23:00 „zítra jsem nemocný“ | nepřítomnost zapsaná, myšlení nad firmou začne hned |
 * | ve 23:00 pokyn a Bára z toho píše zákazníkovi | tah hned, zpráva odejde až po začátku okna |
 * | dva vlastní úkony za noc | každý má svou hodinu |
 * | ve 23:00 vrátí Bářinu zprávu a Bára z toho píše zákazníkovi bez karty | tah hned, zpráva odejde až po začátku okna |
 * | porada, kterou si řemeslník dohodl na 5:30 | proběhne v 5:30 |
 *
 * Oznámení kódu po verdiktu jiné stráže: srážka v `CollisionRetriesTest`, změna termínu v `SkippedChangeNoticeTest`.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Proposals::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    TradesmanTurns::install();
    Outbound::registerTestModules();
    Outbound::at('2026-11-09 10:00');
    Queue::fake();
    $this->scene = Appointments::scene();
    $this->company = $this->scene->company;
    Rules::messagesDefault($this->company);
    CustomerReplyCards::drain();
});

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

/** Plánovač v čase `$at`; vrátí, kolik jobů myšlení nad `$subject` je od začátku testu ve frontě. */
function nightJobsAt(string $at, string $subject): int
{
    Outbound::at($at);
    test()->artisan('assistant:cues')->assertSuccessful();

    return Queue::pushed(RunAssistantTurn::class, fn (RunAssistantTurn $job) => $job->mode === AssistantMode::Watcher && $job->subjectId === $subject)->count();
}

/** Tah Hlídače, jehož model se vždycky zeptá řemeslníka a pošle mu oznámení. */
function nightTurn(object $test, string $room): void
{
    FakeModel::swap([
        Reply::withToolCall(AskForDecisionTool::NAME, ['topic_kind' => 'other', 'question' => 'Zákazník píše. Co mu mám říct?'], id: 'call_ask'),
        Reply::withToolCall(NotifyTradesmanTool::NAME, ['text' => 'Zákazník v noci psal.'], id: 'call_notice'),
        ReplyTurns::silent(),
    ]);
    Turns::run($test->company, $room, AssistantMode::Watcher);
}

/** @return list<string> co řemeslníkovi přišlo z myšlení */
function nightArrived(object $test, string $room): array
{
    return CompanyContext::run($test->company->id, fn () => array_values(Proposal::query()->where('subject_id', $room)->whereIn('type', ['question', 'notice'])->orderBy('created_at')->pluck('type')->all()));
}

/** Otázka z myšlení nad místností `$room` v čase `$askedAt`; vrátí ID karty. */
function nightQuestion(object $test, string $room, string $askedAt): string
{
    Outbound::at($askedAt);
    $card = Proposals::id(Proposals::send($test->company, Proposals::make('question', ['kind' => 'text', 'text' => 'Zaplatil Novák?', 'options' => ['padlo', 'ne']], $room, turnId: Turns::finished($test->company, AssistantMode::Watcher, $room))));
    CustomerReplyCards::drain();

    return $card;
}

/** Stažení zákazníkem přes odkaz žádný příkaz nezapisuje; stojí tu jako událost s aktérem `customer_link` přímo v logu. */
function nightWithdrawnByCustomer(object $test, string $card): void
{
    CompanyContext::run($test->company->id, fn () => DB::transaction(function () use ($test, $card) {
        $withdrawn = app(EventLog::class)->latest(ProposalWithdrawn::class, $card);
        DB::select("select set_config('app.in_action', ?, true)", [$test->company->id]);
        app(EventLog::class)->append(new EventCause($test->company->id, ActorKind::CustomerLink->value, (string) Str::uuid7(), (string) $withdrawn?->causationId), ProposalWithdrawn::class, $card, $withdrawn->payload ?? []);
    }));
}

/** @return list<string> podněty, které vezme tah začatý v `$at` */
function nightTake(object $test, string $type, string $subject, string $at): array
{
    $test->travelTo(Appointments::at($at));

    return CompanyActions::run($test->company, new TakeCues($type, $subject, (string) Str::uuid7()))->data['cue_ids'];
}

/** Podnět z poslední události `$type` agregátu `$id`; událost už zpracovaly konzumenty. */
function nightCueOf(object $test, string $type, string $id): AssistantCue
{
    return CompanyContext::run($test->company->id, fn () => AssistantCue::query()->where('source_ref', app(EventLog::class)->latest($type, $id)?->id)->sole());
}

/** Jako {@see nightCueOf()}, událost se ale stala v čase `$at`: čas jí dávají skutečné hodiny databáze. Konzumenty pustí až potom. */
function nightCueAt(object $test, string $type, string $id, string $at): AssistantCue
{
    $event = (string) CompanyContext::run($test->company->id, fn () => app(EventLog::class)->latest($type, $id)?->id);
    expect(DB::connection(Connections::OWNER)->update('update domain_events set occurred_at = ? where id = ?', [Appointments::at($at)->toIso8601String(), $event]))->toBe(1);
    CustomerReplyCards::drain();

    return nightCueOf($test, $type, $id);
}

/** Uvolnění termínu, které zapsal `$kind` bez stropu verdiktu (vypršelá lhůta, dohoda): stojí tu jako událost přímo v logu. */
function nightReleasedBy(object $test, ActorKind $kind, string $id): void
{
    CompanyContext::run($test->company->id, fn () => DB::transaction(function () use ($test, $kind, $id) {
        $held = DB::table('domain_events')->where('aggregate_id', $id)->orderByDesc('seq')->value('causation_id');
        DB::select("select set_config('app.in_action', ?, true)", [$test->company->id]);
        app(EventLog::class)->append(new EventCause($test->company->id, $kind->value, null, (string) $held, direct: true), AppointmentReleased::class, $id, ['job_id' => $test->scene->jobId, 'reason' => 'expired']);
    }));
}

/** Řemeslník scény napíše v `$at` Báře do rozhovoru; vrátí ID jeho zprávy. */
function nightSaid(object $test, string $at): string
{
    Outbound::at($at);
    $entry = (string) Str::uuid7();
    Conversations::append($test->scene->tradesman(), $test->scene->workerId, 'text_user', ['text' => 'Ten termín u Nováka pusť.'], entryId: $entry);

    return $entry;
}

/** Bára za řemeslníka scény uvolní v `$at` termín v pátek od `$hour` příkazem s klíčem `$key`; vrátí podnět z uvolnění. */
function nightReleasedForHim(object $test, string $key, string $at, string $hour = '09:00'): AssistantCue
{
    $id = $test->scene->held($test->scene->tradesman(), Appointments::slot("2026-11-13 {$hour}"));
    CustomerReplyCards::drain();
    Outbound::at($at);
    Appointments::ok(CompanyActions::run($test->company, new ReleaseAppointment($id), $key, $test->scene->assistantFor()));

    return nightCueAt($test, AppointmentReleased::class, $id, $at);
}

/** Karta z tahu režimu `$mode` nad řemeslníkem scény, který odpovídal na `$entry`. @param array<string, mixed> $payload */
function nightCardFrom(object $test, AssistantMode $mode, ?string $entry, string $type, array $payload, string $room): string
{
    $turn = Turns::finished($test->company, $mode, $test->scene->workerId, lastInputId: $entry);

    return Proposals::id(Proposals::send($test->company, Proposals::make($type, $payload, $room, turnId: $turn)));
}

/** Otázka, na kterou se Bára řemeslníka scény zeptala v rozhovoru; vrátí ID karty. */
function nightAskedInChat(object $test, ?string $entry = null): string
{
    return nightCardFrom($test, AssistantMode::Tradesman, $entry, 'question', ['kind' => 'text', 'text' => 'Bereš zítra Nováka?', 'options' => ['beru', 'ne']], Proposals::room($test->company));
}

/** Kartu `$card` vyřídila za řemeslníka Bára: znaky `$beside` zapisuje vedle odpovědi `Decisions`. @param array<string, mixed> $beside */
function nightDecidedForHim(object $test, string $card, array $beside): void
{
    Proposals::answer($test->company, $test->scene->workerId, $card, ['option' => 'beru']);
    DB::connection(Connections::OWNER)->table('proposals')->where('id', $card)->update(['answer' => json_encode(['option' => 'beru', ...$beside])]);
}

/** Záznam, kterým se výsledek karty `$card` dostal do rozhovoru řemeslníka scény. */
function nightOutcomeEntry(object $test, string $card): string
{
    return (string) UserContext::run($test->scene->workerId, fn () => CompanyContext::run($test->company->id, fn () => ConversationEntry::query()->where('proposal_id', $card)->whereIn('kind', ['text_user', 'proposal_outcome'])->sole()->id));
}

/** Klíč prvního volání nástroje v tahu režimu `$mode` nad řemeslníkem scény, který odpovídal na zprávu `$entry`. */
function nightTurnKey(object $test, AssistantMode $mode, string $entry): string
{
    return TurnKey::call(Turns::finished($test->company, $mode, $test->scene->workerId, lastInputId: $entry), 1, 0);
}

it('zákazník napíše ve 2:01: řemeslníkovi v noci nic nepřijde, i když by se model ptal, a ráno se podnět vykoná jednou', function () {
    $first = Rooms::sms($this->company, '+420777123456', 'Dobrý den, kape mi baterie.');
    $room = (string) $first->roomId;
    Outbound::silent($this->company, (string) $first->senderPersonId);
    CustomerReplyCards::drain();
    CompanyActions::run($this->company, new TakeCues('room', $room, (string) Str::uuid7()));

    Outbound::at('2026-11-10 02:01');
    Rooms::sms($this->company, '+420777123456', 'Teče to po zdi, co mám dělat?');
    CustomerReplyCards::drain();
    $before = Queue::pushed(RunAssistantTurn::class, fn (RunAssistantTurn $job) => $job->mode === AssistantMode::Watcher && $job->subjectId === $room)->count();
    // I job, který ve frontě čekal z večera, začne v noci naprázdno.
    nightTurn($this, $room);
    expect(nightArrived($this, $room))->toBe([])
        ->and(nightJobsAt('2026-11-10 05:59', $room))->toBe($before);

    expect(nightJobsAt('2026-11-10 06:00', $room))->toBe($before + 1);
    nightTurn($this, $room);
    expect(nightArrived($this, $room))->toBe(['question', 'notice']);

    expect(nightJobsAt('2026-11-10 06:20', $room))->toBe($before + 1);
    nightTurn($this, $room);
    expect(nightArrived($this, $room))->toBe(['question', 'notice']);
});

it('podnět z karty se neztratí po dalším nočním podnětu u téhož zákazníka: ráno je oba vezme jeden tah', function () {
    $reply = CustomerReplyCards::raised($this->company, 'Kolik by stála podlaha v obýváku?', 'Podlaha vyjde zhruba na 30 tisíc.');
    Outbound::at('2026-11-09 23:30');
    CardAnswers::answer($this->scene, $reply['card'], ['decision' => 'decline']);
    $card = (string) Proposals::settledCue($this->company, $reply['card'])?->id;
    Outbound::at('2026-11-10 02:00');
    $night = (string) CompanyActions::run($this->company, new RecordCue('room', $reply['room'], CueKind::Event, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), '2026-11-10'))->data['cue_id'];

    expect(nightTake($this, 'room', $reply['room'], '2026-11-10 02:01'))->toBe([])
        ->and(nightTake($this, 'room', $reply['room'], '2026-11-10 06:00'))->toContain($card, $night)
        ->and(nightTake($this, 'room', $reply['room'], '2026-11-10 06:01'))->toBe([]);
});

it('vlastní krok z tahu zákazníka v 5:30: noc hodinu odkladu nezkrátí, ani když tah zákazníka ráno už dávno skončil', function () {
    $room = (string) CompanyContext::run($this->company->id, fn () => JobCustomerRoom::of($this->scene->jobId));
    Outbound::at('2026-11-10 05:30');
    // Tah vložený rovnou: jeho čas jinak dávají skutečné hodiny databáze.
    DB::connection(Connections::OWNER)->table('assistant_turns')->insert([
        'id' => (string) Str::uuid7(), 'company_id' => $this->company->id, 'mode' => AssistantMode::Customer->value, 'subject_type' => 'room', 'subject_id' => $room,
        'trigger' => 'message', 'last_input_id' => (string) Str::uuid7(), 'agent_version' => 'test-1', 'state' => 'done', 'updated_at' => now()->toIso8601String(),
    ]);
    // Vnořený krok parťáka bez klíče tahu: že patří k tahu zákazníka, se pozná jen podle času.
    $this->scene->held($this->scene->assistant(), Appointments::slot('2026-11-12 09:00'));
    CustomerReplyCards::drain();
    $waiting = CompanyContext::run($this->company->id, fn () => AssistantCue::query()->where('subject_id', $room)->where('status', CueStatus::Pending)->where('kind', CueKind::Event)->pluck('id')->all());

    expect($waiting)->not->toBeEmpty()
        ->and(nightTake($this, 'room', $room, '2026-11-10 06:00'))->toBe([])
        ->and(nightTake($this, 'room', $room, '2026-11-10 06:29'))->toBe([])
        ->and(nightTake($this, 'room', $room, '2026-11-10 06:31'))->toEqualCanonicalizing($waiting);
});

it('řemeslník ve 23:00 odpoví na otázku Hlídače: vyřídí se hned, i s další otázkou, a zákazníkovi v noci nic neodejde', function () {
    $room = (string) CompanyContext::run($this->company->id, fn () => JobCustomerRoom::of($this->scene->jobId));
    $card = nightQuestion($this, $room, '2026-11-09 21:00');
    // Podnět bez jeho činu u téhož zákazníka: noční tah ho nevezme.
    Outbound::at('2026-11-09 22:30');
    $other = (string) CompanyActions::run($this->company, new RecordCue('room', $room, CueKind::Event, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), '2026-11-09'))->data['cue_id'];
    $before = nightJobsAt('2026-11-09 22:59', $room);

    Outbound::at('2026-11-09 23:00');
    CardAnswers::answer($this->scene, $card, ['option' => 'padlo']);
    expect(nightJobsAt('2026-11-09 23:00', $room))->toBe($before + 1);

    FakeModel::swap([
        Reply::withToolCall(AskForDecisionTool::NAME, ['topic_kind' => 'other', 'question' => 'Mám zakázku uzavřít?'], id: 'call_ask'),
        Reply::withToolCall(WriteCustomerTool::NAME, ['text' => 'Dobrý den, děkujeme za odpověď.', 'topic' => 'messages'], id: 'call_write'),
        ReplyTurns::checkPasses(),
        ReplyTurns::silent(),
    ]);
    Turns::run($this->company, $room, AssistantMode::Watcher);
    Outbound::dispatch('2026-11-10 05:59');

    $status = fn (string $cue) => CompanyContext::run($this->company->id, fn () => AssistantCue::query()->findOrFail($cue)->status);
    expect($status((string) Proposals::settledCue($this->company, $card)?->id))->toBe(CueStatus::Thought)
        ->and($status($other))->toBe(CueStatus::Pending)
        ->and(nightArrived($this, $room))->toBe(['question', 'question'])
        ->and(array_map(fn (RoomMessage $message) => [$message->status, $message->held_until?->equalTo(Appointments::at('2026-11-10 08:00'))], Outbound::outgoing($this->company, $room)))->toBe([[OutboundStatus::Queued, true]])
        ->and(nightTake($this, 'room', $room, '2026-11-10 06:00'))->toContain($other);
});

it('hodinu od rozhodnutí karty je podnět reakcí na řemeslníka, pak už čeká na ráno', function (string $answeredAt, string $at, bool $taken) {
    $room = Proposals::room($this->company);
    $card = nightQuestion($this, $room, '2026-11-09 20:00');
    Outbound::at($answeredAt);
    CardAnswers::answer($this->scene, $card, ['option' => 'padlo']);
    $cue = (string) Proposals::settledCue($this->company, $card)?->id;

    expect(in_array($cue, nightTake($this, 'room', $room, $at), true))->toBe($taken);
})->with([
    'odpověď těsně před nocí' => ['2026-11-09 21:59:30', '2026-11-09 22:00:10', true],
    'do hodiny' => ['2026-11-09 23:00', '2026-11-09 23:59:59', true],
    'po hodině' => ['2026-11-09 23:00', '2026-11-10 00:00', false],
]);

it('hodina od rozhodnutí se neprodlouží, ani když hodiny databáze jdou napřed před aplikací', function () {
    $room = Proposals::room($this->company);
    $card = nightQuestion($this, $room, '2026-11-09 20:00');
    Outbound::skewed(database: '2026-11-09 23:05', php: '2026-11-09 23:00');
    CardAnswers::answer($this->scene, $card, ['option' => 'padlo']);
    $cue = (string) Proposals::settledCue($this->company, $card)?->id;

    expect(nightTake($this, 'room', $room, '2026-11-10 00:00'))->not->toContain($cue);
});

it('odpověď, kterou za řemeslníka dala dohoda, není jeho čin: podnět čeká na ráno', function () {
    $room = Proposals::room($this->company);
    $card = nightQuestion($this, $room, '2026-11-09 20:00');
    Outbound::at('2026-11-09 23:00');
    CardAnswers::answer($this->scene, $card, ['option' => 'padlo']);
    $cue = (string) Proposals::settledCue($this->company, $card)?->id;
    // Znak, který vedle odpovědi zapisuje `Decisions::answerByAgreement()`.
    DB::connection(Connections::OWNER)->table('proposals')->where('id', $card)->update(['answer' => json_encode(['option' => 'padlo', Answer::BY_AGREEMENT => true])]);

    expect(nightTake($this, 'room', $room, '2026-11-09 23:01'))->not->toContain($cue)
        ->and(nightTake($this, 'room', $room, '2026-11-10 06:00'))->toContain($cue);
});

it('stažená karta: řemeslníkovo zrušení projde hned, stažení Bárou nebo zákazníkem čeká na ráno', function (string $by) {
    $byTradesman = $by === 'řemeslník';
    $room = Proposals::room($this->company);
    Outbound::at('2026-11-08 22:30');
    $card = Proposals::approval($this->company, $room);
    Outbound::at('2026-11-09 23:00');
    if ($byTradesman) {
        // Zrušení nabídne plánovač po 24 hodinách.
        Proposals::followUp();
    }
    $withdrawn = $byTradesman
        ? app(DomainProposals::class)->confirmCancel($this->scene->tradesman(), $card, (string) Str::uuid7())
        : app(DomainProposals::class)->withdraw($this->scene->assistant(), $card, (string) Str::uuid7());
    expect($withdrawn->ok())->toBeTrue();
    CustomerReplyCards::drain();
    if ($by === 'zákazník') {
        nightWithdrawnByCustomer($this, $card);
    }
    // Podnět se zakládá přímo: stažení Bárou ho samo nezaloží.
    $settled = CompanyContext::run($this->company->id, fn () => app(EventLog::class)->latest(ProposalSettled::class, $card)?->id);
    CompanyActions::run($this->company, new RecordCue('room', $room, CueKind::Event, (string) $settled, now()->toIso8601ZuluString('microsecond'), '2026-11-09'));
    $cue = Proposals::settledCue($this->company, $card)?->id;

    expect($cue)->not->toBeNull()
        ->and(in_array($cue, nightTake($this, 'room', $room, '2026-11-09 23:01'), true))->toBe($byTradesman);
})->with(['řemeslník', 'Bára', 'zákazník']);

it('podnět z příkazu karty: karta rozhodnutá řemeslníkem v noci projde hned, vyřízená dohodou jen na jeho pokyn v rozhovoru', function (bool $byAgreement, ?AssistantMode $raisedIn, bool $taken) {
    $id = $this->scene->held($this->scene->tradesman(), Appointments::slot('2026-11-13 09:00'));
    Outbound::at('2026-11-09 22:55');
    $turn = $raisedIn === null ? null : Turns::finished($this->company, $raisedIn, $this->scene->workerId, lastInputId: nightSaid($this, '2026-11-09 22:55'));
    $card = Proposals::id(Proposals::send($this->company, Proposals::make('question', ['kind' => 'appointment_unconfirmed', 'appointment_id' => $id, 'version' => $this->scene->load($id)->version], $id, subjectType: 'appointment', turnId: $turn)));
    CustomerReplyCards::drain();
    Outbound::at('2026-11-09 23:00');
    CardAnswers::answer($this->scene, $card, ['option' => 'release']);
    CustomerReplyCards::drain();
    if ($byAgreement) {
        DB::connection(Connections::OWNER)->table('proposals')->where('id', $card)->update(['answer' => json_encode(['option' => 'release', Answer::BY_AGREEMENT => true])]);
    }
    $cue = nightCueOf($this, AppointmentReleased::class, $id);

    expect(in_array($cue->id, nightTake($this, $cue->subject_type, $cue->subject_id, '2026-11-09 23:01'), true))->toBe($taken);
})->with([
    'řemeslník' => [false, null, true],
    'dohoda, karta bez tahu' => [true, null, false],
    'dohoda, karta z myšlení' => [true, AssistantMode::Watcher, false],
    'dohoda, karta z pokynu v rozhovoru' => [true, AssistantMode::Tradesman, true],
]);

it('úkon v aplikaci mimo kartu: vlastní úkon člena firmy projde v noci hned, úkon kohokoli jiného čeká na ráno', function (string $by, bool $taken) {
    $id = $this->scene->held($this->scene->tradesman(), Appointments::slot('2026-11-13 09:00'));
    CustomerReplyCards::drain();
    $actor = match ($by) {
        'řemeslník' => $this->scene->tradesman(),
        'jiný člen firmy' => Actor::tradesman($this->company->id, Proposals::tradesman($this->company)),
        'Bára za člena bez tahu' => $this->scene->assistantFor(),
        'kód za řemeslníka' => Actor::onBehalfOfTradesman($this->company->id, $this->scene->workerId),
        default => null,
    };
    Outbound::at('2026-11-09 23:00');
    if ($actor !== null) {
        Appointments::ok(CompanyActions::run($this->company, new ReleaseAppointment($id), actor: $actor));
    } else {
        nightReleasedBy($this, $by === 'systém' ? ActorKind::System : ActorKind::Assistant, $id);
    }
    $cue = nightCueAt($this, AppointmentReleased::class, $id, '2026-11-09 23:00');

    expect(in_array($cue->id, nightTake($this, $cue->subject_type, $cue->subject_id, '2026-11-09 23:01'), true))->toBe($taken);
    if (! $taken) {
        expect(nightTake($this, $cue->subject_type, $cue->subject_id, '2026-11-10 06:00'))->toContain($cue->id);
    }
})->with([
    'řemeslník' => ['řemeslník', true],
    'jiný člen firmy' => ['jiný člen firmy', true],
    'Bára za člena bez tahu' => ['Bára za člena bez tahu', false],
    'kód za řemeslníka' => ['kód za řemeslníka', false],
    'Bára' => ['Bára', false],
    'systém' => ['systém', false],
]);

it('zákazník v noci zruší domluvený termín přes odkaz: podnět čeká na ráno', function () {
    $id = $this->scene->agreed(Appointments::slot('2026-11-13 09:00'));
    CustomerReplyCards::drain();
    Outbound::at('2026-11-09 23:00');
    Appointments::ok($this->scene->cancel($this->scene->customer(), $id));
    $cue = nightCueAt($this, AppointmentCancelled::class, $id, '2026-11-09 23:00');

    expect(nightTake($this, $cue->subject_type, $cue->subject_id, '2026-11-09 23:01'))->not->toContain($cue->id)
        ->and(nightTake($this, $cue->subject_type, $cue->subject_id, '2026-11-10 06:00'))->toContain($cue->id);
});

it('vlastní úkon v aplikaci platí v noci hodinu, pak podnět čeká na ráno', function (string $actedAt, string $at, bool $taken) {
    $id = $this->scene->held($this->scene->tradesman(), Appointments::slot('2026-11-13 09:00'));
    CustomerReplyCards::drain();
    Outbound::at($actedAt);
    Appointments::ok(CompanyActions::run($this->company, new ReleaseAppointment($id), actor: $this->scene->tradesman()));
    $cue = nightCueAt($this, AppointmentReleased::class, $id, $actedAt);

    expect(in_array($cue->id, nightTake($this, $cue->subject_type, $cue->subject_id, $at), true))->toBe($taken);
    if (! $taken) {
        expect(nightTake($this, $cue->subject_type, $cue->subject_id, '2026-11-10 05:59'))->not->toContain($cue->id)
            ->and(nightTake($this, $cue->subject_type, $cue->subject_id, '2026-11-10 06:00'))->toContain($cue->id);
    }
})->with([
    'úkon těsně před nocí' => ['2026-11-09 21:59:30', '2026-11-09 22:00:10', true],
    'do hodiny' => ['2026-11-09 23:00', '2026-11-09 23:59:59', true],
    'po hodině (i výpadek fronty)' => ['2026-11-09 23:00', '2026-11-10 00:00', false],
]);

it('dva vlastní úkony za noc: každý má svou hodinu, novější starší nepustí', function () {
    $first = $this->scene->held($this->scene->tradesman(), Appointments::slot('2026-11-13 09:00'));
    $second = $this->scene->held($this->scene->tradesman(), Appointments::slot('2026-11-14 09:00'));
    CustomerReplyCards::drain();
    $release = function (string $id, string $at): AssistantCue {
        Outbound::at($at);
        Appointments::ok(CompanyActions::run($this->company, new ReleaseAppointment($id), actor: $this->scene->tradesman()));

        return nightCueAt($this, AppointmentReleased::class, $id, $at);
    };
    $older = $release($first, '2026-11-09 22:30');
    $newer = $release($second, '2026-11-09 23:40');

    expect(nightTake($this, $newer->subject_type, $newer->subject_id, '2026-11-09 23:45'))->toContain($newer->id)->not->toContain($older->id)
        ->and(nightTake($this, $older->subject_type, $older->subject_id, '2026-11-10 06:00'))->toContain($older->id)->not->toContain($newer->id);
});

it('úkon Báry za řemeslníka: v noci projde jen na jeho pokyn v rozhovoru, aktér sám nestačí', function (string $from, bool $taken) {
    $entry = nightSaid($this, '2026-11-09 23:00');
    $key = match ($from) {
        'zpráva z rozhovoru' => InvocationKeys::fromMessage('agreed_appointment', $entry, 'x'),
        'neznámá zpráva' => InvocationKeys::fromMessage('agreed_appointment', (string) Str::uuid7(), 'x'),
        'klíč bez zprávy' => 'night-chat',
        default => nightTurnKey($this, AssistantMode::from($from), $entry),
    };
    $cue = nightReleasedForHim($this, $key, '2026-11-09 23:01');

    expect(in_array($cue->id, nightTake($this, $cue->subject_type, $cue->subject_id, '2026-11-09 23:02'), true))->toBe($taken);
    if (! $taken) {
        expect(nightTake($this, $cue->subject_type, $cue->subject_id, '2026-11-10 06:00'))->toContain($cue->id);
    }
})->with([
    'tah rozhovoru' => [AssistantMode::Tradesman->value, true],
    'zpráva z rozhovoru' => ['zpráva z rozhovoru', true],
    'myšlení a porada' => [AssistantMode::Watcher->value, false],
    'tah zákazníka' => [AssistantMode::Customer->value, false],
    'telefon' => [AssistantMode::Phone->value, false],
    'diktát' => [AssistantMode::Dictation->value, false],
    'hledání v Šuplíku' => [AssistantMode::DrawerSearch->value, false],
    'neznámá zpráva' => ['neznámá zpráva', false],
    'klíč bez zprávy' => ['klíč bez zprávy', false],
]);

it('pokyn v rozhovoru platí v noci hodinu od pokynu, ne od úkonu', function (string $saidAt, string $actedAt, string $at, bool $taken, bool $byMessage) {
    $entry = nightSaid($this, $saidAt);
    $key = $byMessage ? InvocationKeys::fromMessage('agreed_appointment', $entry, 'x') : nightTurnKey($this, AssistantMode::Tradesman, $entry);
    $cue = nightReleasedForHim($this, $key, $actedAt);

    expect(in_array($cue->id, nightTake($this, $cue->subject_type, $cue->subject_id, $at), true))->toBe($taken);
})->with([
    'do hodiny' => ['2026-11-09 23:00', '2026-11-09 23:01', '2026-11-09 23:59:59', true],
    'po hodině' => ['2026-11-09 23:00', '2026-11-09 23:01', '2026-11-10 00:00', false],
    'Bára pokyn vykonala až po výpadku modelu' => ['2026-11-09 22:30', '2026-11-09 23:40', '2026-11-09 23:41', false],
    'tah po úkonu vzal ještě další zprávu' => ['2026-11-09 23:40', '2026-11-09 22:30', '2026-11-09 23:41', false],
])->with(['klíč tahu' => false, 'klíč zprávy' => true]);

it('dva pokyny za noc: každý má svou hodinu, novější starší nepustí', function () {
    $older = nightReleasedForHim($this, nightTurnKey($this, AssistantMode::Tradesman, nightSaid($this, '2026-11-09 22:30')), '2026-11-09 22:31');
    $newer = nightReleasedForHim($this, nightTurnKey($this, AssistantMode::Tradesman, nightSaid($this, '2026-11-09 23:40')), '2026-11-09 23:41', '13:00');

    expect(nightTake($this, $newer->subject_type, $newer->subject_id, '2026-11-09 23:45'))->toContain($newer->id)->not->toContain($older->id)
        ->and(nightTake($this, $older->subject_type, $older->subject_id, '2026-11-10 06:00'))->toContain($older->id)->not->toContain($newer->id);
});

it('výsledek karty doručený pozdě hodinu neobnoví: běží od chvíle, kdy řemeslník kartu rozhodl (#2523 S1)', function (string $answeredAt, string $deliveredAt, string $at, bool $taken, array $answer, bool $byMessage) {
    Outbound::at('2026-11-09 22:00');
    $card = nightAskedInChat($this);
    CustomerReplyCards::drain();
    Outbound::at($answeredAt);
    expect(Proposals::answer($this->company, $this->scene->workerId, $card, $answer)->ok())->toBeTrue();
    // Worker stál: výsledek se do rozhovoru zapíše až teď a tah z něj něco udělá.
    Outbound::at($deliveredAt);
    CustomerReplyCards::drain();
    $entry = nightOutcomeEntry($this, $card);
    $key = $byMessage ? InvocationKeys::fromMessage('agreed_appointment', $entry, 'x') : nightTurnKey($this, AssistantMode::Tradesman, $entry);
    $cue = nightReleasedForHim($this, $key, $deliveredAt);

    expect(in_array($cue->id, nightTake($this, $cue->subject_type, $cue->subject_id, $at), true))->toBe($taken);
    if (! $taken) {
        expect(nightTake($this, $cue->subject_type, $cue->subject_id, '2026-11-10 06:00'))->toContain($cue->id);
    }
})->with([
    'worker stál do 0:30' => ['2026-11-09 22:10', '2026-11-10 00:30', '2026-11-10 00:31', false],
    'výsledek přišel do hodiny' => ['2026-11-09 22:10', '2026-11-09 22:40', '2026-11-09 22:41', true],
    'hodina uplynula od odpovědi, ne od výsledku' => ['2026-11-09 22:10', '2026-11-09 22:40', '2026-11-09 23:10', false],
])->with(['ťuknutá možnost' => [['option' => 'beru']], 'vlastní slova do karty' => [['text' => 'Beru, ale až po obědě.']]])
    ->with(['klíč tahu' => false, 'klíč zprávy' => true]);

it('kartu za řemeslníka vyřídila Bára: hodina běží od jeho slov, ne od zápisu odpovědi, u karty i u tahu z jejího výsledku', function (string $handledAt, bool $taken, bool $byAgreement) {
    $said = nightSaid($this, '2026-11-09 22:10');
    Outbound::at($handledAt);
    $card = nightAskedInChat($this, $said);
    // Co mezi jeho větou a výsledkem řekla Bára, jeho slova nejsou.
    Conversations::append($this->scene->assistantFor(), $this->scene->workerId, 'text_assistant', ['text' => 'Moment, vyřizuju to.']);
    nightDecidedForHim($this, $card, $byAgreement ? [Answer::BY_AGREEMENT => true, CardConversation::AWAITED => true] : [Answer::ENTRY => $said, CardConversation::AWAITED => true]);
    CustomerReplyCards::drain();
    $room = (string) Proposals::load($this->company, $card)->subject_id;
    $settled = CompanyContext::run($this->company->id, fn () => app(EventLog::class)->latest(ProposalSettled::class, $card)?->id);
    CompanyActions::run($this->company, new RecordCue('room', $room, CueKind::Event, (string) $settled, now()->toIso8601ZuluString('microsecond'), '2026-11-09'));
    $ofCard = (string) Proposals::settledCue($this->company, $card)?->id;
    $ofTurn = nightReleasedForHim($this, nightTurnKey($this, AssistantMode::Tradesman, nightOutcomeEntry($this, $card)), $handledAt);
    $at = Appointments::at($handledAt)->addMinute()->setTimezone('Europe/Prague')->format('Y-m-d H:i');

    // Obojí je nad toutéž místností, takže to vezme jeden tah.
    expect($ofTurn->subject_id)->toBe($room)
        ->and(array_values(array_intersect([$ofCard, $ofTurn->id], nightTake($this, 'room', $room, $at))))->toBe($taken ? [$ofCard, $ofTurn->id] : []);
})->with(['hned' => ['2026-11-09 22:11', true], 'až po výpadku' => ['2026-11-10 00:30', false]])
    ->with(['dohoda' => true, 'jeho věta v rozhovoru' => false]);

it('karta z pokynu v rozhovoru, kterou stáhla Bára, jeho čin není: podnět čeká na ráno', function () {
    $card = nightAskedInChat($this, nightSaid($this, '2026-11-09 23:00'));
    CustomerReplyCards::drain();
    expect(app(DomainProposals::class)->withdraw($this->scene->assistant(), $card, (string) Str::uuid7())->ok())->toBeTrue();
    CustomerReplyCards::drain();
    $room = (string) Proposals::load($this->company, $card)->subject_id;
    // Podnět se zakládá přímo: stažení Bárou ho samo nezaloží.
    $settled = CompanyContext::run($this->company->id, fn () => app(EventLog::class)->latest(ProposalSettled::class, $card)?->id);
    CompanyActions::run($this->company, new RecordCue('room', $room, CueKind::Event, (string) $settled, now()->toIso8601ZuluString('microsecond'), '2026-11-09'));
    $cue = (string) Proposals::settledCue($this->company, $card)?->id;

    expect(nightTake($this, 'room', $room, '2026-11-09 23:01'))->not->toContain($cue)
        ->and(nightTake($this, 'room', $room, '2026-11-10 06:00'))->toContain($cue);
});

it('zapsaná platba z karty, kterou řemeslník v noci schválil sám: podnět projde hodinu od schválení (#2523 L1)', function (AssistantMode $raisedIn, string $at, bool $taken) {
    $job = DocumentDrafts::job($this->company);
    $invoice = DocumentDrafts::create($this->company, job: $job);
    Appointments::ok(CompanyActions::run($this->company, new IssueDocumentContent($invoice, lumpSum: 100000)));
    CustomerReplyCards::drain();
    // Kartu z rozhovoru drží jeho zpráva, kartu z myšlení otázka, na kterou odpověděl (`record_payment_on_answer`).
    $said = nightSaid($this, '2026-11-09 21:30');
    $source = $raisedIn === AssistantMode::Watcher ? nightQuestion($this, Proposals::room($this->company), '2026-11-09 21:30') : $said;
    $card = nightCardFrom($this, $raisedIn, $said, 'approval', ['command' => ['type' => RecordPaymentCommand::NAME, 'input' => ['document_id' => $invoice, 'amount' => null, 'told_at' => null, 'message_id' => $source]]], Proposals::room($this->company));
    CustomerReplyCards::drain();
    Outbound::at('2026-11-09 23:02');
    CardAnswers::answer($this->scene, $card, ['decision' => 'approve']);
    $payment = (string) CompanyContext::run($this->company->id, fn () => DB::table('payments')->value('id'));
    $cue = nightCueOf($this, PaymentRecorded::class, $payment);

    expect(in_array($cue->id, nightTake($this, $cue->subject_type, $cue->subject_id, $at), true))->toBe($taken);
    if (! $taken) {
        expect(nightTake($this, $cue->subject_type, $cue->subject_id, '2026-11-10 06:00'))->toContain($cue->id);
    }
})->with(['karta z rozhovoru' => AssistantMode::Tradesman, 'karta z myšlení' => AssistantMode::Watcher])
    ->with(['do hodiny' => ['2026-11-10 00:01', true], 'po hodině' => ['2026-11-10 00:02', false]]);

it('řemeslník ve 23:00 napíše „zítra jsem nemocný“: Bára zapíše nepřítomnost a myšlení nad firmou začne hned', function () {
    $company = $this->company->id;
    $before = nightJobsAt('2026-11-09 22:59', $company);
    Outbound::at('2026-11-09 23:00');
    TradesmanTurns::ask($this->scene, 'Zítra jsem nemocný.', [
        Reply::withToolCall(RecordAbsenceTool::NAME, ['appointments_decided' => false, 'first_day' => '2026-11-10', 'return_date' => '2026-11-11']),
        Reply::withText('Zapsala jsem to.'),
    ]);
    $absence = (string) CompanyContext::run($company, fn () => DB::table('absences')->value('id'));
    $cue = nightCueAt($this, AbsenceRecorded::class, $absence, '2026-11-09 23:00');

    expect($cue->subject_id)->toBe($company)
        ->and(nightJobsAt('2026-11-09 23:00', $company))->toBe($before + 1)
        ->and(nightTake($this, $cue->subject_type, $company, '2026-11-09 23:01'))->toContain($cue->id);
});

it('pokyn v rozhovoru ve 23:00: myšlení běží hned, ale zpráva zákazníkovi z něj odejde až v 8:00', function () {
    $room = (string) CompanyContext::run($this->company->id, fn () => JobCustomerRoom::of($this->scene->jobId));
    $before = nightJobsAt('2026-11-09 22:59', $room);
    $cue = nightReleasedForHim($this, nightTurnKey($this, AssistantMode::Tradesman, nightSaid($this, '2026-11-09 23:00')), '2026-11-09 23:00');
    expect($cue->subject_id)->toBe($room)
        ->and(nightJobsAt('2026-11-09 23:00', $room))->toBeGreaterThan($before);

    FakeModel::swap([
        Reply::withToolCall(WriteCustomerTool::NAME, ['text' => 'Dobrý den, ozvu se s jiným termínem.', 'topic' => 'messages'], id: 'call_write'),
        ReplyTurns::checkPasses(),
        ReplyTurns::silent(),
    ]);
    Turns::run($this->company, $room, AssistantMode::Watcher);
    Outbound::dispatch('2026-11-10 05:59');

    expect(CompanyContext::run($this->company->id, fn () => AssistantCue::query()->findOrFail($cue->id)->status))->toBe(CueStatus::Thought)
        ->and(array_map(fn (RoomMessage $sent) => [$sent->status, $sent->held_until?->equalTo(Appointments::at('2026-11-10 08:00'))], Outbound::outgoing($this->company, $room)))->toBe([[OutboundStatus::Queued, true]]);
});

it('řemeslník ve 23:00 vrátí zprávu v aplikaci: tah běží hned, ale zpráva zákazníkovi bez karty v noci neodejde', function () {
    $room = (string) CompanyContext::run($this->company->id, fn () => JobCustomerRoom::of($this->scene->jobId));
    Outbound::at('2026-11-09 22:50');
    $message = Outbound::queued($this->company, Outbound::send($this->company, $room, new ReminderTemplate, InitiatedBy::Assistant))->id;
    CustomerReplyCards::drain();
    $before = nightJobsAt('2026-11-09 22:59', $room);

    Outbound::at('2026-11-09 23:00');
    Appointments::ok(CompanyActions::run($this->company, new UndoMessage($message), actor: $this->scene->tradesman()));
    $cue = nightCueAt($this, MessageStatusChanged::class, $message, '2026-11-09 23:00');
    expect(nightJobsAt('2026-11-09 23:00', $room))->toBe($before + 1);

    FakeModel::swap([
        Reply::withToolCall(WriteCustomerTool::NAME, ['text' => 'Dobrý den, ozvu se s jiným termínem.', 'topic' => 'messages'], id: 'call_write'),
        ReplyTurns::checkPasses(),
        ReplyTurns::silent(),
    ]);
    Turns::run($this->company, $room, AssistantMode::Watcher);
    Outbound::dispatch('2026-11-10 05:59');

    expect(CompanyContext::run($this->company->id, fn () => AssistantCue::query()->findOrFail($cue->id)->status))->toBe(CueStatus::Thought)
        ->and(array_map(fn (RoomMessage $sent) => [$sent->status, $sent->held_until?->equalTo(Appointments::at('2026-11-10 08:00'))], Outbound::outgoing($this->company, $room)))
        ->toBe([[OutboundStatus::Undone, true], [OutboundStatus::Queued, true]]);
});

it('hranice noci platí pro každý druh podnětu kromě porady', function (CueKind $kind, string $at, bool $taken) {
    $room = (string) Str::uuid7();
    $this->travelTo(Appointments::at($at));
    $cue = CompanyActions::run($this->company, new RecordCue('room', $room, $kind, "test:{$at}", now()->toIso8601ZuluString('microsecond'), (string) $this->company->today()))->data;

    expect(nightTake($this, 'room', $room, $at))->toBe($taken ? [$cue['cue_id']] : []);
    $stored = CompanyContext::run($this->company->id, fn () => AssistantCue::query()->findOrFail($cue['cue_id']));
    expect($stored->status)->toBe($taken ? CueStatus::Thought : CueStatus::Pending);
    if (! $taken) {
        expect($stored->due_at->equalTo(Appointments::at('2026-11-10 06:00')))->toBeTrue()
            ->and((string) $stored->local_date)->toBe('2026-11-10');
    }
})->with(['událost' => CueKind::Event, 'časovač' => CueKind::Timer, 'podívej se znovu' => CueKind::Revisit])
    ->with([
        '21:59:59' => ['2026-11-09 21:59:59', true],
        '22:00' => ['2026-11-09 22:00', false],
        '5:59:59' => ['2026-11-10 05:59:59', false],
        '6:00' => ['2026-11-10 06:00', true],
    ]);

it('noc je v pásmu firmy: v Londýně začíná ve 23:00 pražského času', function () {
    DB::connection(Connections::OWNER)->table('companies')->where('id', $this->company->id)->update(['timezone' => 'Europe/London']);
    $this->company = Companies::find($this->company->id);
    $room = (string) Str::uuid7();
    $record = fn (string $ref) => CompanyActions::run($this->company, new RecordCue('room', $room, CueKind::Event, $ref, now()->toIso8601ZuluString('microsecond'), '2026-11-09'))->data;

    $this->travelTo(Appointments::at('2026-11-09 22:59'));
    expect($record('test:evening')['wake'])->toBeTrue();
    $this->travelTo(Appointments::at('2026-11-09 23:00'));
    expect($record('test:night')['wake'])->toBeFalse();
});

it('porada v čase, na kterém se s řemeslníkem dohodla, proběhne i před šestou', function () {
    $this->travelTo(Appointments::at('2026-11-09 19:00'));
    Rules::agree($this->company, 'briefing_time', 'company', null, 'Ozvi se v půl šesté.', ['morning' => '05:30', 'evening' => '18:00']);
    Outbound::at('2026-11-10 05:30');
    ActivityRuns::plan($this->company);
    app(ActivityPlanner::class)->run($this->company->id, 'briefing');

    expect(nightJobsAt('2026-11-10 05:30', $this->company->id))->toBe(1)
        ->and(nightTake($this, CueSubject::COMPANY, $this->company->id, '2026-11-10 05:30'))->toHaveCount(1);
});
