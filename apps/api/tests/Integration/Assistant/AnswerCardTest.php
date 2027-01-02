<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Appointments\EndReason;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Context\Dossier\Observations\AnsweredPaymentQuestions\AnsweredPaymentQuestions;
use App\Domain\Assistant\FollowUp\RunFollowUpTurn;
use App\Domain\Assistant\Gate\ToolInput\ToolInputStep;
use App\Domain\Assistant\Subjects\Conversation\CardOutcomes;
use App\Domain\Assistant\Tools\AnswerCard\AnswerCardTool;
use App\Domain\Assistant\Tools\CloseHandoff\CloseHandoffTool;
use App\Domain\Assistant\Tools\ProposeRule\ProposeRuleTool;
use App\Domain\Assistant\Tools\SuggestOtherTime\SuggestOtherTimeTool;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Events\CueSubject;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\CardConversation;
use App\Domain\Proposals\Informing\About;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Types\Answer;
use App\Domain\Proposals\Types\Notice\NoticeType;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Proposals\Types\Question\Contents\Handoff\HandoffContent;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\Timezone;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\CardOutcomeWaits;
use Tests\Support\Assistant\Dossiers;
use Tests\Support\Assistant\FollowUpTurns;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\SentenceAnswers;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Conversations;
use Tests\Support\Outbound;
use Tests\Support\Proposals;
use Tests\Support\Proposals\TestCommand;
use Tests\Support\Rooms;

/*
 * Odpověď na čekající kartu větou (#1604, story #1597 UC-5; #1809, zakladatel 6. 12. 2026: „Ano, všechny karty“): řemeslník
 * řekne Báře „potvrď mu to“ nebo „ne, tohle nechci“ a Bára zapíše na kartu touž odpověď, jakou by dal ťuknutím. Kterou kartu a co myslí, posoudí model (tady fake); kód hlídá firmu, viditelnost,
 * stav karty, druh obsahu a platnost odpovědi. Přes šev: tah zákazníka s `create_appointment`, tah řemeslníka s fake
 * modelem, konzumenti událostí a joby navazujících tahů. „Teď“ je pondělí 9. 11. 2026 10:00, lhůta podržení úterý 12:00.
 */

uses(CleanDatabase::class);

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

beforeEach(function () {
    Proposals::registerTestModules();
    CardOutcomeWaits::install();
    TradesmanTurns::install();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    $this->scene = Appointments::scene();
    app(EventConsumers::class)->run();
    $this->company = $this->scene->company;
    $this->room = HoldTurns::room($this->scene);
});

/** Zákazník si v tahu podrží středu 9:00; vrátí ID termínu a karty k podržení. */
function sentenceHeld(mixed $test): array
{
    FakeModel::swap([HoldTurns::call(HoldTurns::input(Appointments::slot('2026-11-11 09:00'), $test->scene->jobId)), ReplyTurns::call('Středu 9:00 jsem podržela, ještě ji ověřím.'), ReplyTurns::checkPasses()]);
    Turns::run($test->company, $test->room);
    Turns::drainEvents();
    [$appointment] = HoldTurns::appointments($test->scene);

    return [$appointment->id, sentenceCards($test, 'appointment_request')[0]->id];
}

/** @return list<Proposal> otázky firmy s obsahem `$kind` od nejstarší */
function sentenceCards(mixed $test, string $kind): array
{
    return CompanyContext::run($test->company->id, fn () => array_values(Proposal::query()->where('type', 'question')->where('payload->kind', $kind)->orderBy('created_at')->orderBy('id')->get()->all()));
}

/** Volání `answer_card` s možností otázky `$option`; bez ní jsou jeho slova vlastní odpovědí. */
function sentenceAnswer(?string $card, string $said, ?string $option = null, string $id = 'call_answer'): Reply
{
    return sentenceChoice($card, $said, $option === null ? null : ['option' => $option], $id);
}

/** Volání `answer_card` s odpovědí karty `$choice` (`null` = jeho vlastní slova). */
function sentenceChoice(?string $card, string $said, ?array $choice, string $id = 'call_answer'): Reply
{
    return Reply::withToolCall(AnswerCardTool::NAME, [...($card === null ? [] : ['proposal_id' => $card]), 'said' => $said, ...($choice === null ? [] : ['answer' => $choice])], id: $id);
}

/** @return list<string> potvrzení termínu zákazníkovi (šablona `appointment_confirmed`) */
function sentenceConfirmations(mixed $test): array
{
    return CompanyContext::run($test->company->id, fn () => DB::table('room_messages')->where('template', 'appointment_confirmed')->pluck('room_id')->all());
}

/** Otázka s obsahem `$kind` k termínu `$appointment` scény `$scene` v subjektu `$subject` (místnost, nebo rozhovor uživatele); vrátí její ID. */
function sentenceOtherCard(Appointments $scene, string $subject, string $kind, string $appointment, string $subjectType = 'room'): string
{
    $payload = ['kind' => $kind, 'appointment_id' => $appointment, 'version' => $scene->load($appointment)->version];

    return Proposals::id(Proposals::raise($scene->company, 'question', $payload, $subject, subjectType: $subjectType));
}

it('„potvrď mu to“, jedna čekající karta: potvrzeno a zákazník dostane potvrzení; v deníku tahu je krok s kartou a příkazem', function () {
    [$appointment, $card] = sentenceHeld($this);

    $results = SentenceAnswers::turn($this, $this->scene, 'Potvrď mu to.', sentenceAnswer($card, 'Potvrď mu to', 'confirm'));
    $answered = Proposals::load($this->company, $card);
    $step = CompanyContext::run($this->company->id, fn () => DB::table('assistant_turn_steps')->where('kind', 'tool_result')->where('tool_name', AnswerCardTool::NAME)->sole());

    // Příkaz karty provede vykonavatel mimo tah; nástroj na výsledek počká a řekne, na jaký příkaz karta vedla (#1821).
    expect($results)->toBe([[sprintf(AnswerCardTool::SETTLED, AnswerCardTool::answerLabel(['option' => 'confirm']), 'confirm_appointment'), false]])
        ->and($answered->status)->toBe(ProposalStatus::Answered)
        ->and($answered->answer)->toEqual(['option' => 'confirm', 'said' => 'Potvrď mu to', 'message' => 'Potvrď mu to.', Answer::ENTRY => TradesmanTurns::lastSaid($this->scene), CardConversation::AWAITED => true])
        ->and($answered->answered_by)->toBe($this->scene->workerId)
        ->and($answered->outcome)->toBe(SettlementOutcome::Answered)
        ->and($this->scene->load($appointment)->state)->toBe(AppointmentState::Agreed)
        ->and(sentenceConfirmations($this))->toBe([$this->room])
        ->and($step->proposal_id)->toBe($card)
        ->and($step->action_invocation_id)->not->toBeNull()
        ->and($step->is_error)->toBeFalse();
});

it('ťuknutí i věta vedou na týž příkaz karty a zákazník dostane totéž', function (bool $bySentence) {
    [$appointment, $card] = sentenceHeld($this);

    if ($bySentence) {
        SentenceAnswers::turn($this, $this->scene, 'Potvrď mu to.', sentenceAnswer($card, 'Potvrď mu to', 'confirm'));
    } else {
        Proposals::answer($this->company, $this->scene->workerId, $card, ['option' => 'confirm']);
        Turns::drainEvents();
    }

    expect(SentenceAnswers::command($this->company, $card))->toBe(['confirm_appointment', ['appointment_id' => $appointment, 'version' => 1]])
        ->and(Proposals::load($this->company, $card)->outcome)->toBe(SettlementOutcome::Answered)
        ->and($this->scene->load($appointment)->state)->toBe(AppointmentState::Agreed)
        ->and(sentenceConfirmations($this))->toBe([$this->room]);
})->with(['ťuknutí' => [false], 'věta' => [true]]);

it('„dej mu radši čtvrtek“: jeho slova jdou na kartu jako vlastní odpověď, Bára dá čas na kartu a po „pošli mu to“ ho zákazník dostane nabídnutý', function () {
    [$appointment, $request] = sentenceHeld($this);
    $words = 'Dej mu radši čtvrtek v devět.';

    SentenceAnswers::turn($this, $this->scene, $words, sentenceAnswer($request, $words));
    $answeredIn = TradesmanTurns::lastSaid($this->scene);
    $timezone = Timezone::fromName(Appointments::TIMEZONE);
    $thursday = Appointments::slot('2026-11-12 09:00');
    // Navazující tah běží až po odpovědi Báry: karta s časem přijde po ní (ze stejné sekundy by se za novější nebrala).
    SentenceAnswers::later($this);
    $suggested = FollowUpTurns::run(FollowUpTurns::job(), [
        Reply::withToolCall(SuggestOtherTimeTool::NAME, ['parts' => [IsoTimeRange::toFieldsIn($thursday, $timezone)], 'chosen_by' => SuggestOtherTimeTool::BY_ASSISTANT], id: 'call_time'),
        ReplyTurns::call('Ještě to ladím s řemeslníkem, ozvu se.'), ReplyTurns::checkPasses(),
    ]);
    $input = json_decode(Turns::inputsOf(FollowUpTurns::turnPrompt($suggested)), true)[0];
    [$time] = sentenceCards($this, 'appointment_time');

    expect(Proposals::load($this->company, $request)->answer)->toBe(['text' => $words, 'message' => $words, Answer::ENTRY => $answeredIn, CardConversation::AWAITED => true])
        ->and($input)->toMatchArray(['body' => $words, 'from' => 'tradesman_answer'])
        ->and($this->scene->load($appointment)->state)->toBe(AppointmentState::AwaitingTradesman);

    $results = SentenceAnswers::turn($this, $this->scene, 'Jo, to mu pošli.', sentenceAnswer($time->id, 'to mu pošli', 'confirm', 'call_confirm'));
    $offers = Queue::pushed(RunFollowUpTurn::class, fn (RunFollowUpTurn $job) => $job->proposalId === $time->id);

    expect($results)->toBe([[sprintf(AnswerCardTool::SETTLED, AnswerCardTool::answerLabel(['option' => 'confirm']), 'propose_appointment_time'), false]])
        ->and(SentenceAnswers::command($this->company, $time->id)[0])->toBe('propose_appointment_time')
        ->and(Proposals::load($this->company, $time->id)->outcome)->toBe(SettlementOutcome::Answered)
        ->and($this->scene->load($appointment)->state)->toBe(AppointmentState::AwaitingCustomer)
        ->and($offers)->toHaveCount(1)
        ->and(sentenceConfirmations($this))->toBe([]);
});

it('dvě čekající karty a nejasná věta: Bára se zeptá a bez jednoznačné karty se nic neprovede', function () {
    [$first, $request] = sentenceHeld($this);
    $neighbour = $this->scene->otherCustomer('602333444');
    $second = $neighbour->held($neighbour->customer(), Appointments::slot('2026-11-13 09:00'));
    $other = sentenceOtherCard($neighbour, HoldTurns::room($neighbour), 'appointment_request', $second);

    // Model kartu nepozná a zeptá se; volání bez karty brána odmítne dřív, než nástroj cokoli udělá.
    $asked = TradesmanTurns::ask($this->scene, 'Potvrď mu to.', [Reply::withText('Kterou myslíš, středu, nebo pátek?')]);
    $results = SentenceAnswers::turn($this, $this->scene, 'No tu jednu.', sentenceAnswer(null, 'tu jednu', 'confirm'));

    expect($asked->prompts())->not->toBeEmpty()
        ->and($results)->toHaveCount(1)
        ->and($results[0][0])->toStartWith(ToolInputStep::INVALID_INPUT)
        ->and($results[0][1])->toBeTrue()
        ->and(Proposals::load($this->company, $request)->status)->toBe(ProposalStatus::Pending)
        ->and(Proposals::load($this->company, $other)->status)->toBe(ProposalStatus::Pending)
        ->and($this->scene->load($first)->state)->toBe(AppointmentState::AwaitingTradesman)
        ->and($this->scene->load($second)->state)->toBe(AppointmentState::AwaitingTradesman)
        ->and(sentenceConfirmations($this))->toBe([]);
});

it('karta vypršela: Bára dostane pravdivý stav karty i termínu a nic se nezapíše', function () {
    [$appointment, $card] = sentenceHeld($this);
    Outbound::at('2026-11-10 12:01');
    Appointments::timers();
    Turns::drainEvents();
    expect($this->scene->load($appointment))->state->toBe(AppointmentState::Released)->end_reason->toBe(EndReason::Expired);
    BlindFake::knows($card, 'test chyby: vypršelá karta mezi čekajícími v promptu není; fake ji posílá schválně a nástroj má říct její stav');

    $results = SentenceAnswers::turn($this, $this->scene, 'Potvrď mu to.', sentenceAnswer($card, 'Potvrď mu to', 'confirm'));
    $state = json_encode(['card_status' => 'withdrawn', 'appointments' => [['id' => $appointment, 'state' => 'released', 'end_reason' => 'expired']]], JSON_UNESCAPED_UNICODE);

    expect($results)->toBe([[sprintf(AnswerCardTool::NOT_WAITING, $state), true]])
        ->and(Proposals::load($this->company, $card)->status)->toBe(ProposalStatus::Withdrawn)
        ->and(Proposals::load($this->company, $card)->answer)->toBeNull()
        ->and($this->scene->load($appointment)->state)->toBe(AppointmentState::Released)
        ->and(sentenceConfirmations($this))->toBe([]);
});

it('karta už odpovězená ťuknutím: Bára dostane stav, odpověď zůstane jeho a zákazník nedostane nic navíc', function () {
    [$appointment, $card] = sentenceHeld($this);
    Proposals::answer($this->company, $this->scene->workerId, $card, ['option' => 'confirm']);
    Turns::drainEvents();
    BlindFake::knows($card, 'test chyby: odpovězená karta mezi čekajícími v promptu není; fake ji posílá schválně a nástroj má říct její stav');

    $results = SentenceAnswers::turn($this, $this->scene, 'Odmítni to.', sentenceAnswer($card, 'Odmítni to', 'decline'));
    $state = json_encode(['card_status' => 'answered', 'appointments' => [['id' => $appointment, 'state' => 'agreed', 'end_reason' => null]]], JSON_UNESCAPED_UNICODE);

    expect($results)->toBe([[sprintf(AnswerCardTool::NOT_WAITING, $state), true]])
        ->and(Proposals::load($this->company, $card)->answer)->toBe(['option' => 'confirm'])
        ->and($this->scene->load($appointment)->state)->toBe(AppointmentState::Agreed)
        ->and(sentenceConfirmations($this))->toBe([$this->room]);
});

it('karta cizí firmy: Bára ji nevidí a nic se nezapíše', function () {
    $foreign = Appointments::scene();
    $held = $foreign->held($foreign->customer(), Appointments::slot('2026-11-11 09:00'));
    $card = sentenceOtherCard($foreign, HoldTurns::room($foreign), 'appointment_request', $held);
    BlindFake::knows($card, 'test chyby: karta cizí firmy v promptu není; fake ji posílá schválně a nástroj ji nesmí najít');

    $results = SentenceAnswers::turn($this, $this->scene, 'Potvrď mu to.', sentenceAnswer($card, 'Potvrď mu to', 'confirm'));

    expect($results)->toBe([[AnswerCardTool::NOT_FOUND, true]])
        ->and(Proposals::load($foreign->company, $card)->status)->toBe(ProposalStatus::Pending)
        ->and($foreign->load($held)->state)->toBe(AppointmentState::AwaitingTradesman);
});

it('karta ze soukromého rozhovoru kolegy: Bára ji nevidí, nic se nezapíše a její stav neprozradí', function (bool $decided) {
    $held = $this->scene->held($this->scene->customer(), Appointments::slot('2026-11-11 09:00'));
    $colleague = Proposals::tradesman($this->company);
    $card = sentenceOtherCard($this->scene, $colleague, 'appointment_request', $held, 'conversation');
    if ($decided) {
        Proposals::answer($this->company, $colleague, $card, ['option' => 'decline']);
        Turns::drainEvents();
    }
    $before = Proposals::load($this->company, $card);
    BlindFake::knows($card, 'test chyby: soukromá karta kolegy, kterou model nemá odkud znát; fake ji posílá schválně a nástroj má říct, že tu není');

    $results = SentenceAnswers::turn($this, $this->scene, 'Potvrď mu to.', sentenceAnswer($card, 'Potvrď mu to', 'confirm'));

    expect($results)->toBe([[AnswerCardTool::NOT_FOUND, true]])
        ->and(Proposals::load($this->company, $card)->status)->toBe($before->status)
        ->and(Proposals::load($this->company, $card)->answer)->toBe($before->answer);
})->with(['čeká' => [false], 'rozhodnutá' => [true]]);

/** Předání bez tématu s jedinou volbou slevy (`Bez slevy: …`, #64). */
const SENTENCE_HANDOFF = ['reason' => 'no_customer_reply', 'after_input_id' => null, 'last_input_id' => '00000000-0000-4000-8000-000000000002', 'pending_tools' => [], 'customer_notified' => true,
    'discount_options' => [['discount_bp' => 0, 'payable' => 700000, 'currency' => 'CZK', 'tax_note' => 's DPH']]];

/** `$payload` null = obsah k termínu scény; jinak obsah karty v místnosti. Odpověď `$choice` obsah nabízí, nebo jsou to jeho slova (`null`). */
it('karta jiného druhu nebo možnost, kterou karta nemá: nic se nezapíše a karta dál čeká', function (string $kind, ?array $payload, ?array $choice, string $result) {
    $held = $this->scene->held($this->scene->customer(), Appointments::slot('2026-11-11 09:00'));
    $card = $payload === null ? sentenceOtherCard($this->scene, $this->room, $kind, $held) : Proposals::id(Proposals::raise($this->company, 'question', ['kind' => $kind, ...$payload], $this->room));

    $results = SentenceAnswers::turn($this, $this->scene, 'Uvolni to.', sentenceChoice($card, 'Uvolni to', $choice));

    expect($results)->toBe([[$result, true]])
        ->and(Proposals::load($this->company, $card)->status)->toBe(ProposalStatus::Pending)
        ->and($this->scene->load($held)->state)->toBe(AppointmentState::AwaitingTradesman);
})->with([
    'žádost o termín bez té možnosti' => ['appointment_request', null, ['option' => 'release'], AnswerCardTool::INVALID_ANSWER],
    // Předání zavírá jen `close_handoff` (#616): ani nabídnutá možnost, ani jeho slova.
    'předání: volba slevy' => ['handoff', SENTENCE_HANDOFF, ['option' => (new HandoffContent)->options(SENTENCE_HANDOFF)[0]], AnswerCardTool::CLOSES_ELSEWHERE],
    'předání: jeho slova' => ['handoff', SENTENCE_HANDOFF, null, AnswerCardTool::CLOSES_ELSEWHERE],
]);

it('věc, kterou jeho slova nezavřou ani jiným nástrojem (oznámení): Bára se nedozví, že to jde přes close_handoff', function () {
    $notice = Proposals::id(Proposals::raise($this->company, NoticeType::NAME, ['text' => 'Provedeno bez ptaní.'], $this->room));

    $results = SentenceAnswers::turn($this, $this->scene, 'Dobře.', sentenceChoice($notice, 'Dobře.', null));

    expect($results)->toBe([[AnswerCardTool::NOT_BY_SENTENCE, true]]);
});

it('poznámku zákazníka vyřídí jeho věta, možností i vlastními slovy (#1522)', function (?array $choice, ?string $command) {
    // Poznámka je z tahu se zákazníkem jako ve skutečnosti: výsledek karty z místnosti jde tomu, kdo ji vyřídil.
    $turn = Turns::finished($this->company, AssistantMode::Customer, $this->room);
    $card = Proposals::id(Proposals::send($this->company, Proposals::make('question', ['kind' => 'customer_note', 'text' => 'Platím vždy hotově.', 'about_money' => true], $this->room, turnId: $turn)));

    $results = SentenceAnswers::turn($this, $this->scene, 'Jo, to si pamatuj.', sentenceChoice($card, 'Jo, to si pamatuj', $choice));

    expect($results[0][1])->toBeFalse()
        ->and(Proposals::load($this->company, $card)->status)->toBe(ProposalStatus::Answered)
        ->and(SentenceAnswers::command($this->company, $card)[0])->toBe($command)
        // Poznámka je jen o paměti: odpověď na ni myšlení nebudí a mezi odpověďmi o platbě ve složce není.
        ->and(Proposals::settledCue($this->company, $card))->toBeNull()
        ->and(Dossiers::of($this->company, CueSubject::ROOM, $this->room, now()->toImmutable())['observations'])->not->toHaveKey(AnsweredPaymentQuestions::NAME);
})->with([
    'zapamatovat' => [['option' => 'remember'], 'remember_customer_note'],
    'zahodit' => [['option' => 'discard'], null],
    'jeho slova' => [null, null],
]);

it('kartu o platbě vyřídí jeho věta jako ťuknutí, volbou i vlastními slovy; zavřít jako předání nejde (#1522)', function (?array $choice, string $said) {
    $turn = Turns::finished($this->company, AssistantMode::Customer, $this->room);
    $payload = ['kind' => 'handoff', ...SENTENCE_HANDOFF, 'discount_options' => [], 'topic_kind' => 'payment', 'requested_discount_bp' => null, 'quote_id' => null, 'payment' => ['invoice' => null]];
    $card = Proposals::id(Proposals::send($this->company, Proposals::make('question', $payload, $this->room, turnId: $turn)));
    $open = CompanyContext::run($this->company->id, fn () => app(ProposalTypes::class)->sentenceQuestionOf(Proposal::query()->findOrFail($card)));

    $closed = SentenceAnswers::turn($this, $this->scene, $said, Reply::withToolCall(CloseHandoffTool::NAME, ['proposal_id' => $card, 'said' => $said, 'tell_customer' => false], id: 'call_close'));
    expect($closed)->toBe([[CloseHandoffTool::NOT_CLOSABLE, true]])
        ->and(Proposals::load($this->company, $card)->status)->toBe(ProposalStatus::Pending)
        ->and($open)->toContain('Zaplatil: řemeslník potvrzuje, že zákazník zaplatil');

    $results = SentenceAnswers::turn($this, $this->scene, $said, sentenceChoice($card, $said, $choice));
    $answered = Proposals::load($this->company, $card);

    expect($results[0][1])->toBeFalse()
        ->and($answered->status)->toBe(ProposalStatus::Answered)
        ->and($answered->answer)->toMatchArray($choice ?? ['text' => $said])
        ->and(SentenceAnswers::command($this->company, $card)[0])->toBe('settle_invoice_reminder')
        // Co volbou rozhodl a co se stalo, má Bára v rozhovoru jako fakt, ne jen jeho slova.
        ->and(CompanyContext::run($this->company->id, fn () => app(CardOutcomes::class)->of([$card => $answered])[$card]['choice'] ?? null))->{$choice === null ? 'toBeNull' : 'toStartWith'}(...($choice === null ? [] : ['Řemeslník potvrdil, že zákazník zaplatil.']));
})->with([
    'jo zaplatil' => [['option' => 'Zaplatil'], 'jo zaplatil'],
    'vlastní slova' => [null, 'zavolám mu sám'],
]);

it('slova, která v jeho zprávě nejsou, se nezapíšou', function () {
    [, $card] = sentenceHeld($this);

    $results = SentenceAnswers::turn($this, $this->scene, 'Co je nového?', sentenceAnswer($card, 'Potvrď mu to', 'confirm'));

    expect($results)->toBe([[AnswerCardTool::NOT_HIS_WORDS, true]])
        ->and(Proposals::load($this->company, $card)->status)->toBe(ProposalStatus::Pending);
});

/** Karta schválení odpovědi zákazníkovi místnosti scény s testovacím příkazem; vrátí její ID. */
function sentenceApproval(mixed $test, bool $requiresSignature = false, string $text = 'Zákazníkovi bych odpověděla takhle'): string
{
    return Proposals::approval($test->company, $test->room, requiresSignature: $requiresSignature, text: $text);
}

/** @return list<array<string, mixed>> `open_proposals`, jak je dostal model v prvním promptu tahu */
function sentenceOpenCards(FakeModel $model): array
{
    $data = TradesmanTurns::subject($model->prompts()[0]->system);

    return $data['conversation']['open_proposals'] ?? [];
}

it('karta schválení: model má její odpovědi v open_proposals a „ne, tohle nechci“ ji odmítne jako ťuknutí; druhá karta dál čeká (#1809)', function () {
    $card = sentenceApproval($this);
    $other = Proposals::question($this->company, $this->room);
    TestCommand::$executed = [];

    SentenceAnswers::later($this);
    $model = TradesmanTurns::ask($this->scene, 'Ne, tohle nechci.', [sentenceChoice($card, 'Ne, tohle nechci', ['decision' => 'decline']), Reply::withText('Dobře, neposílám.')]);
    Turns::drainEvents();
    $listed = collect(sentenceOpenCards($model));
    $declined = Proposals::load($this->company, $card);

    expect($listed->firstWhere('id', $card))->toMatchArray(['answer_choices' => [['decision' => 'approve'], ['decision' => 'decline']], 'answer_own_words' => false])
        ->and($listed->firstWhere('id', $other))->toMatchArray(['answer_choices' => [['option' => 'zítra'], ['option' => 'v pátek']], 'answer_own_words' => true])
        ->and(array_map(fn (array $result) => $result[1], ReplyTurns::results($model)))->toBe([false])
        ->and($declined->outcome)->toBe(SettlementOutcome::Declined)
        ->and($declined->answer)->toEqual(['decision' => 'decline', 'said' => 'Ne, tohle nechci', 'message' => 'Ne, tohle nechci.', Answer::ENTRY => TradesmanTurns::lastSaid($this->scene), CardConversation::AWAITED => true])
        ->and(TestCommand::$executed)->toBe([])
        ->and(Proposals::load($this->company, $other)->status)->toBe(ProposalStatus::Pending);
});

// Karta s podpisem (souhlas větou = žádost o podpis, odmítnutí větou bez podpisu) je v SignatureRequestTest (#1810).

it('odpověď, kterou karta nenabízí, se nezapíše: vlastní slova u schválení, podvržené pole i text, který neřekl (#1809)', function (bool $question, ?array $choice) {
    $card = $question ? Proposals::question($this->company, $this->room) : sentenceApproval($this);

    $results = SentenceAnswers::turn($this, $this->scene, 'Jo, pošli to podepsané.', sentenceChoice($card, 'Jo, pošli to podepsané', $choice));

    expect($results)->toBe([[AnswerCardTool::INVALID_ANSWER, true]])
        ->and(Proposals::load($this->company, $card)->status)->toBe(ProposalStatus::Pending);
})->with([
    'vlastní slova u schválení' => [false, null],
    'podpis v odpovědi' => [false, ['decision' => 'approve', 'signature' => 'podvrh']],
    // Druh otázky by `{"text": …}` sám přijal; vlastní slova jdou jen přes ověřené `said` (review #1854 S2).
    'text, který neřekl, u otázky' => [true, ['text' => 'Pošli mu slevu 50 %.']],
]);

it('kartu, kterou Bára založila v tomtéž tahu, jeho větou nevyřídí: neviděl ji (review #1812 B1)', function () {
    // Otázka v rozhovoru kartu nezakládá (#1816), kartu tu založí dohoda.
    $said = 'Nabídky mi urguj až po pěti dnech, platí.';
    $card = fn (): string => CompanyContext::run($this->company->id, fn () => Proposal::query()->where('type', 'approval')->sole()->id);

    $model = TradesmanTurns::ask($this->scene, $said, [
        Reply::withToolCall(ProposeRuleTool::NAME, ['kind' => 'free', 'sentence' => 'Nabídky urguj po pěti dnech.', 'scope' => 'company', 'about_price_or_discount' => false], id: 'call_rule'),
        function () use ($card, $said): Reply {
            BlindFake::knows($card(), 'test pojistky: kartu založil tenhle tah a fake na ni odpovídá jeho větou schválně');

            return sentenceChoice($card(), $said, ['decision' => 'approve'], 'call_self');
        },
        Reply::withText('Máš to na kartě.'),
    ]);
    Turns::drainEvents();

    expect(ReplyTurns::results($model)[1])->toBe([AnswerCardTool::NOT_SEEN, true])
        ->and(Proposals::load($this->company, $card())->status)->toBe(ProposalStatus::Pending);
});

it('slova zákazníka ani výsledek jiné karty od systému nejsou jeho slova (#1809)', function (bool $customer) {
    Rooms::sms($this->company, '777123456', 'Jo, pošlete mi to.');
    // Ťuknutá karta z jeho rozhovoru: její vyřízení zapíše výsledek od systému, větu za něj už ne (review #1854 L1, #1828).
    TradesmanTurns::ask($this->scene, 'Pošli Novákovi potvrzení.', [Reply::withText('Dám ti to ke schválení.')]);
    Turns::drainEvents();
    $turn = collect(Turns::all($this->company))->last()->id;
    $tapped = Proposals::id(Proposals::send($this->company, Proposals::make('approval', ['text' => 'Poslat Novákovi potvrzení?', 'command' => ['type' => 'test_command', 'input' => []]], $this->room, turnId: $turn)));
    $card = sentenceApproval($this);
    Proposals::answer($this->company, $this->scene->workerId, $tapped, ['decision' => 'decline']);
    Turns::drainEvents();

    $results = SentenceAnswers::turn($this, $this->scene, 'Co dál?', sentenceChoice($card, $customer ? 'Jo, pošlete mi to' : 'Nechci to', ['decision' => $customer ? 'approve' : 'decline']));

    expect(TradesmanTurns::entries($this->scene))->toContain(['proposal_outcome', ['starts_turn' => true]])->not->toContain(['text_user', ['text' => 'Nechci to.']])
        ->and($results)->toBe([[AnswerCardTool::NOT_HIS_WORDS, true]])
        ->and(Proposals::load($this->company, $card)->status)->toBe(ProposalStatus::Pending);
})->with(['slova zákazníka' => [true], 'výsledek ťuknuté karty' => [false]]);

/*
 * Kdy (ms po 10:05:00) napsal svoje zprávy se slovy „Potvrď mu to“ a kdy vznikla karta: vyřídí ji, jen když vznikla
 * aspoň o celou sekundu dřív než poslední z nich (review #1854 S1). Výsledek karty bez tahu jde tomu, kdo na ni odpověděl
 * (#1819): tah na něj počká a dostane `SETTLED` jako u karty z místnosti.
 */
it('karta, která vznikla až po jeho zprávě (žádost o termín bez tahu), se jeho větou nevyřídí; založená před ní ano (review #1854 S1)', function (array $messagesAt, int $cardAt, bool $answered) {
    $held = $this->scene->held($this->scene->customer(), Appointments::slot('2026-11-11 09:00'));
    $at = fn (int $ms) => $this->travelTo(Appointments::at('2026-11-09 10:05')->addMilliseconds($ms));
    $card = null;
    foreach (collect($messagesAt)->map(fn (int $ms) => ['message', $ms])->push(['card', $cardAt])->sortBy(1) as [$what, $ms]) {
        $at($ms);
        $what === 'message'
            ? Conversations::append($this->scene->tradesman(), $this->scene->workerId, 'text_user', ['text' => 'Potvrď mu to.'])
            : $card = Proposals::id(Proposals::send($this->company, new RaiseProposal('question', 'appointment', $held, ['kind' => 'appointment_request', 'appointment_id' => $held, 'version' => $this->scene->load($held)->version], "test:{$held}", about: About::card())));
    }
    $at(max([...$messagesAt, $cardAt]) + 1000);

    $model = FakeModel::swap([sentenceAnswer($card, 'Potvrď mu to', 'confirm'), Reply::withText('Hotovo.')]);
    TradesmanTurns::run($this->scene);
    Turns::drainEvents();

    expect(Proposals::load($this->company, $card)->turn_id)->toBeNull()
        ->and(array_map(fn (array $result) => [explode("\n\n", $result[0])[0], $result[1]], ReplyTurns::results($model)))
        ->toBe([$answered ? [sprintf(AnswerCardTool::SETTLED, '{"option":"confirm"}', 'confirm_appointment'), false] : [AnswerCardTool::NOT_SEEN, true]])
        ->and(CardOutcomeWaits::$waits > 0)->toBe($answered)
        ->and(Proposals::load($this->company, $card)->status)->toBe($answered ? ProposalStatus::Answered : ProposalStatus::Pending);
})->with([
    'po jeho zprávě' => [[0], 1000, false],
    'v téže sekundě po jeho zprávě' => [[300], 700, false],
    'před jeho zprávou' => [[1000], 0, true],
    // Rozhoduje poslední jeho zpráva s těmi slovy, ne první.
    'mezi dvěma jeho zprávami se stejnými slovy' => [[0, 2000], 1000, true],
]);
