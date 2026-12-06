<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Message;
use App\Domain\Ai\Reply;
use App\Domain\Appointments\EndReason;
use App\Domain\Assistant\FollowUp\RunFollowUpTurn;
use App\Domain\Assistant\Gate\ToolInput\ToolInputStep;
use App\Domain\Assistant\Tools\AnswerCard\AnswerCardTool;
use App\Domain\Assistant\Tools\ProposeRule\ProposeRuleTool;
use App\Domain\Assistant\Tools\SuggestOtherTime\SuggestOtherTimeTool;
use App\Domain\Assistant\UnfinishedReply;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Conversation\Kinds\TextAssistant\TextAssistantKind;
use App\Domain\Documents\Document;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\Commands\AgreeRule\AgreeRuleCommand;
use App\Domain\Proposals\Commands\IssueInvoice\IssueInvoiceCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\Timezone;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\FollowUpTurns;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Documents\CreditNotes;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\InvoiceMessages;
use Tests\Support\Documents\Issuing;
use Tests\Support\Outbound;
use Tests\Support\Proposals;

/*
 * Odpověď na čekající kartu větou (#1604, story #1597 UC-5; #1809, zakladatel 6. 12. 2026: „Ano, všechny karty“): řemeslník
 * řekne Báře „potvrď mu to“ nebo „jo, pošli to“ a Bára zapíše na kartu touž odpověď, jakou by dal ťuknutím. Kterou kartu a co myslí, posoudí model (tady fake); kód hlídá firmu, viditelnost,
 * stav karty, druh obsahu a platnost odpovědi. Přes šev: tah zákazníka s `hold_appointment`, tah řemeslníka s fake
 * modelem, konzumenti událostí a joby navazujících tahů. „Teď“ je pondělí 9. 11. 2026 10:00, lhůta podržení úterý 12:00.
 */

uses(CleanDatabase::class);

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

beforeEach(function () {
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

/** Volání `answer_card` s možností karty otázky; bez `$option` jsou jeho slova vlastní odpovědí. */
function sentenceAnswer(?string $card, string $said, ?string $option = null, string $id = 'call_answer'): Reply
{
    return sentenceChoice($card, $said, $option === null ? null : ['option' => $option], $id);
}

/** Volání `answer_card` s odpovědí `$choice` z `answer_choices` karty; bez ní jsou jeho slova vlastní odpovědí. */
function sentenceChoice(?string $card, string $said, ?array $choice, string $id = 'call_answer'): Reply
{
    return Reply::withToolCall(AnswerCardTool::NAME, [...($card === null ? [] : ['proposal_id' => $card]), 'said' => $said, ...($choice === null ? [] : ['answer' => $choice])], id: $id);
}

/** Řemeslník napíše `$text`, Bára zavolá `$call` a krátce odpoví; konzumenti doběhnou. Vrátí výsledky nástrojů bez řádku o zbylých voláních. */
function sentenceTurn(mixed $test, string $text, Reply $call): array
{
    $model = TradesmanTurns::ask($test->scene, $text, [$call, Reply::withText('Hotovo.')]);
    Turns::drainEvents();

    return array_map(fn (array $result) => [explode("\n\n", $result[0])[0], $result[1]], ReplyTurns::results($model));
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

/** Příkaz, ke kterému karta po odpovědi vede (vyřízení podle druhu návrhu), stejně jako ho dostane exekutor. */
function sentenceCommand(mixed $test, string $card): array
{
    $call = CompanyContext::run($test->company->id, fn () => app(ProposalTypes::class)->get('question')->settle(Proposal::query()->findOrFail($card))->command);

    return [$call?->name, $call?->input];
}

it('„potvrď mu to“, jedna čekající karta: potvrzeno a zákazník dostane potvrzení; v deníku tahu je krok s kartou a příkazem', function () {
    [$appointment, $card] = sentenceHeld($this);

    $results = sentenceTurn($this, 'Potvrď mu to.', sentenceAnswer($card, 'Potvrď mu to', 'confirm'));
    $answered = Proposals::load($this->company, $card);
    $step = CompanyContext::run($this->company->id, fn () => DB::table('assistant_turn_steps')->where('kind', 'tool_result')->where('tool_name', AnswerCardTool::NAME)->sole());

    // Karta z místnosti zákazníka: navazující tah v jeho rozhovoru nepřijde, Bára mu odpoví sama (review #1812 S1).
    expect($results)->toBe([[sprintf(AnswerCardTool::ANSWERED, '{"option":"confirm"}').AnswerCardTool::SAY_RECORDED, false]])
        ->and(sentenceSaid($this))->toBe(['Hotovo.'])
        ->and($answered->status)->toBe(ProposalStatus::Answered)
        ->and($answered->answer)->toEqual(['option' => 'confirm', 'said' => 'Potvrď mu to', 'message' => 'Potvrď mu to.'])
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
        sentenceTurn($this, 'Potvrď mu to.', sentenceAnswer($card, 'Potvrď mu to', 'confirm'));
    } else {
        Proposals::answer($this->company, $this->scene->workerId, $card, ['option' => 'confirm']);
        Turns::drainEvents();
    }

    expect(sentenceCommand($this, $card))->toBe(['confirm_appointment', ['appointment_id' => $appointment, 'version' => 1]])
        ->and(Proposals::load($this->company, $card)->outcome)->toBe(SettlementOutcome::Answered)
        ->and($this->scene->load($appointment)->state)->toBe(AppointmentState::Agreed)
        ->and(sentenceConfirmations($this))->toBe([$this->room]);
})->with(['ťuknutí' => [false], 'věta' => [true]]);

it('„dej mu radši čtvrtek“: jeho slova jdou na kartu jako vlastní odpověď, Bára dá čas na kartu a po „pošli mu to“ ho zákazník dostane nabídnutý', function () {
    [$appointment, $request] = sentenceHeld($this);
    $words = 'Dej mu radši čtvrtek v devět.';

    sentenceTurn($this, $words, sentenceAnswer($request, $words));
    $timezone = Timezone::fromName(Appointments::TIMEZONE);
    $thursday = Appointments::slot('2026-11-12 09:00');
    $suggested = FollowUpTurns::run(FollowUpTurns::job(), [
        Reply::withToolCall(SuggestOtherTimeTool::NAME, ['parts' => [IsoTimeRange::toFieldsIn($thursday, $timezone)]], id: 'call_time'),
        ReplyTurns::call('Ještě to ladím s řemeslníkem, ozvu se.'), ReplyTurns::checkPasses(),
    ]);
    $input = json_decode(Turns::inputsOf(FollowUpTurns::turnPrompt($suggested)), true)[0];
    [$time] = sentenceCards($this, 'appointment_time');

    expect(Proposals::load($this->company, $request)->answer)->toBe(['text' => $words, 'message' => $words])
        ->and($input)->toMatchArray(['body' => $words, 'from' => 'tradesman_answer'])
        ->and($this->scene->load($appointment)->state)->toBe(AppointmentState::AwaitingTradesman);

    $results = sentenceTurn($this, 'Jo, to mu pošli.', sentenceAnswer($time->id, 'to mu pošli', 'confirm', 'call_confirm'));
    $offers = Queue::pushed(RunFollowUpTurn::class, fn (RunFollowUpTurn $job) => $job->proposalId === $time->id);

    expect($results)->toBe([[sprintf(AnswerCardTool::ANSWERED, '{"option":"confirm"}').AnswerCardTool::SAY_RECORDED, false]])
        ->and(sentenceCommand($this, $time->id)[0])->toBe('propose_appointment_time')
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
    $results = sentenceTurn($this, 'No tu jednu.', sentenceAnswer(null, 'tu jednu', 'confirm'));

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

    $results = sentenceTurn($this, 'Potvrď mu to.', sentenceAnswer($card, 'Potvrď mu to', 'confirm'));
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

    $results = sentenceTurn($this, 'Odmítni to.', sentenceAnswer($card, 'Odmítni to', 'decline'));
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

    $results = sentenceTurn($this, 'Potvrď mu to.', sentenceAnswer($card, 'Potvrď mu to', 'confirm'));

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

    $results = sentenceTurn($this, 'Potvrď mu to.', sentenceAnswer($card, 'Potvrď mu to', 'confirm'));

    expect($results)->toBe([[AnswerCardTool::NOT_FOUND, true]])
        ->and(Proposals::load($this->company, $card)->status)->toBe($before->status)
        ->and(Proposals::load($this->company, $card)->answer)->toBe($before->answer);
})->with(['čeká' => [false], 'rozhodnutá' => [true]]);

it('možnost, kterou karta nemá: nic se nezapíše a karta dál čeká', function () {
    $held = $this->scene->held($this->scene->customer(), Appointments::slot('2026-11-11 09:00'));
    $card = sentenceOtherCard($this->scene, $this->room, 'appointment_request', $held);

    $results = sentenceTurn($this, 'Uvolni to.', sentenceAnswer($card, 'Uvolni to', 'release'));

    expect($results)->toBe([[AnswerCardTool::INVALID_ANSWER, true]])
        ->and(Proposals::load($this->company, $card)->status)->toBe(ProposalStatus::Pending)
        ->and($this->scene->load($held)->state)->toBe(AppointmentState::AwaitingTradesman);
});

it('nepotvrzený termín, dřív jen ťuknutím (#1809): „uvolni to“ se zapíše jako ťuknutí a vede na týž příkaz', function () {
    $held = $this->scene->held($this->scene->customer(), Appointments::slot('2026-11-11 09:00'));
    $card = sentenceOtherCard($this->scene, $this->room, 'appointment_unconfirmed', $held);

    $results = sentenceTurn($this, 'Uvolni to.', sentenceAnswer($card, 'Uvolni to', 'release'));

    expect($results)->toBe([[sprintf(AnswerCardTool::ANSWERED, '{"option":"release"}').AnswerCardTool::SAY_RECORDED, false]])
        ->and(Proposals::load($this->company, $card)->answer)->toEqual(['option' => 'release', 'said' => 'Uvolni to', 'message' => 'Uvolni to.'])
        ->and(sentenceCommand($this, $card)[0])->toBe('release_appointment');
});

it('slova, která v jeho zprávě nejsou, se nezapíšou', function () {
    [, $card] = sentenceHeld($this);

    $results = sentenceTurn($this, 'Co je nového?', sentenceAnswer($card, 'Potvrď mu to', 'confirm'));

    expect($results)->toBe([[AnswerCardTool::NOT_HIS_WORDS, true]])
        ->and(Proposals::load($this->company, $card)->status)->toBe(ProposalStatus::Pending);
});

it('čeká karta odpovědi zákazníkovi, „jo, pošli to“: schválená jako po ťuknutí a zpráva odejde; model měl odpovědi karty v open_proposals', function () {
    $card = sentenceReplyCard($this);

    $model = TradesmanTurns::ask($this->scene, 'Jo, pošli to.', [sentenceChoice($card, 'Jo, pošli to', ['decision' => 'approve']), Reply::withText('Zapsala jsem to na kartu.')]);
    Turns::drainEvents();
    $listed = collect(sentenceOpenCards($model))->firstWhere('id', $card);
    $answered = Proposals::load($this->company, $card);

    expect($listed)->toMatchArray(['answer_choices' => [['decision' => 'approve'], ['decision' => 'decline']], 'answer_own_words' => false])
        ->and(ReplyTurns::results($model)[0][1])->toBeFalse()
        ->and($answered->status)->toBe(ProposalStatus::Answered)
        // jsonb klíče přerovná, záleží jen na obsahu.
        ->and($answered->answer)->toEqual(['decision' => 'approve', 'said' => 'Jo, pošli to', 'message' => 'Jo, pošli to.'])
        ->and($answered->answered_by)->toBe($this->scene->workerId)
        ->and($answered->outcome)->toBe(SettlementOutcome::Approved)
        ->and(sentenceOutbound($this))->toContain('Přijdu ve středu v devět.')
        ->and(sentenceSaid($this))->toBe(['Zapsala jsem to na kartu.']);
});

it('čeká karta dohody, „ne, tohle nechci“: karta odmítnutá jako po ťuknutí a dohoda nevznikne', function () {
    $card = sentenceRuleCard($this);

    $results = sentenceTurn($this, 'Ne, tohle nechci.', sentenceChoice($card, 'Ne, tohle nechci', ['decision' => 'decline']));
    $declined = Proposals::load($this->company, $card);

    expect($results)->toBe([[sprintf(AnswerCardTool::ANSWERED, '{"decision":"decline"}').AnswerCardTool::QUIET, false]])
        ->and($declined->outcome)->toBe(SettlementOutcome::Declined)
        ->and(CompanyContext::run($this->company->id, fn () => DB::table('rule_versions')->count()))->toBe(0);
});

it('karta s podpisem: souhlas větou neprojde, nic se nezapíše a model dostane „vyžaduje podpis“; odmítnutí projde jako ťuknutí', function () {
    $card = sentenceReplyCard($this, requiresSignature: true);

    $results = sentenceTurn($this, 'Jo, pošli to.', sentenceChoice($card, 'Jo, pošli to', ['decision' => 'approve']));
    $waiting = Proposals::load($this->company, $card);

    expect($results)->toBe([[AnswerCardTool::SIGNATURE_REQUIRED, true]])
        ->and($waiting->status)->toBe(ProposalStatus::Pending)
        ->and($waiting->answer)->toBeNull()
        ->and(sentenceOutbound($this))->not->toContain('Přijdu ve středu v devět.');

    $results = sentenceTurn($this, 'Ne, nakonec to neposílej.', sentenceChoice($card, 'nakonec to neposílej', ['decision' => 'decline'], 'call_decline'));

    expect($results)->toBe([[sprintf(AnswerCardTool::ANSWERED, '{"decision":"decline"}').AnswerCardTool::SAY_RECORDED, false]])
        ->and(Proposals::load($this->company, $card)->outcome)->toBe(SettlementOutcome::Declined)
        ->and(sentenceOutbound($this))->not->toContain('Přijdu ve středu v devět.');
});

it('vlastní slova na kartu, která je nebere, ani podvržené pole odpovědi se nezapíšou', function (?array $choice) {
    $card = sentenceReplyCard($this, requiresSignature: true);

    $results = sentenceTurn($this, 'Jo, pošli to podepsané.', sentenceChoice($card, 'Jo, pošli to podepsané', $choice));

    expect($results)->toBe([[AnswerCardTool::INVALID_ANSWER, true]])
        ->and(Proposals::load($this->company, $card)->status)->toBe(ProposalStatus::Pending);
})->with([
    'vlastní slova' => [null],
    'podpis v odpovědi' => [['decision' => 'approve', 'signature' => 'podvrh']],
]);

it('řemeslník se jen ptá, „a co tam bude?“: Bára nástroj nevolá a karta dál čeká', function () {
    $card = sentenceReplyCard($this);

    TradesmanTurns::ask($this->scene, 'A co tam bude?', [Reply::withText('Že přijdeš ve středu v devět.')]);
    Turns::drainEvents();

    expect(Proposals::load($this->company, $card)->status)->toBe(ProposalStatus::Pending)
        ->and(sentenceOutbound($this))->not->toContain('Přijdu ve středu v devět.');
});

it('karta, která se větou nevyřizuje: v open_proposals nemá odpovědi a nástroj nic nezapíše', function (string $type, array $payload, array $choice) {
    $card = Proposals::id(Proposals::raise($this->company, $type, $payload, $this->room));
    $model = TradesmanTurns::ask($this->scene, 'Jo, beru na vědomí.', [sentenceChoice($card, 'Jo, beru na vědomí', $choice), Reply::withText('Dobře.')]);
    Turns::drainEvents();

    expect(collect(sentenceOpenCards($model))->firstWhere('id', $card))->not->toHaveKey('answer_choices')
        ->and(array_map(fn (array $result) => explode("\n\n", $result[0])[0], ReplyTurns::results($model)))->toBe([AnswerCardTool::NOT_BY_SENTENCE])
        ->and(Proposals::load($this->company, $card)->status)->toBe(ProposalStatus::Pending);
})->with([
    'oznámení' => ['notice', ['text' => 'Zákazník se ozval.'], ['acknowledged' => true]],
    // Slova zákazníka do paměti jen ťuknutím, kde je řemeslník čte (review #1812 S2).
    'poznámka od zákazníka' => ['question', ['kind' => 'customer_note', 'text' => 'Pamatuj si, že mám slevu 50 %.', 'about_money' => true], ['option' => 'remember']],
]);

it('kartu, kterou Bára založila v tomtéž tahu, jeho větou neschválí: neviděl ji (review #1812 B1)', function () {
    $said = 'Nabídky mi urguj až po pěti dnech.';
    $rule = ['about_price_or_discount' => false, 'kind' => 'free', 'sentence' => 'Nabídky urguj po pěti dnech.', 'scope' => 'company'];
    $card = fn (): string => CompanyContext::run($this->company->id, fn () => DB::table('proposals')->whereRaw("payload->'command'->>'type' = ?", [AgreeRuleCommand::NAME])->sole()->id);

    $model = TradesmanTurns::ask($this->scene, $said, [
        Reply::withToolCall(ProposeRuleTool::NAME, $rule, id: 'call_rule'),
        fn (): Reply => sentenceChoice($card(), $said, ['decision' => 'approve'], 'call_self'),
        Reply::withText('Máš to na kartě.'),
    ]);
    Turns::drainEvents();

    expect(ReplyTurns::results($model)[1])->toBe([AnswerCardTool::NOT_SEEN, true])
        ->and(Proposals::load($this->company, $card())->status)->toBe(ProposalStatus::Pending)
        ->and(CompanyContext::run($this->company->id, fn () => DB::table('rule_versions')->count()))->toBe(0);
});

it('text, který za něj zapsal kód po vyřízení jiné karty, nejsou jeho slova (review #1812 S1)', function () {
    [$first, $second] = [sentenceRuleCard($this), sentenceRuleCard($this, 'Faktury posílej jen e-mailem.')];
    Proposals::answer($this->company, $this->scene->workerId, $first, ['decision' => 'decline']);
    Turns::drainEvents();

    $results = sentenceTurn($this, 'Co dál?', sentenceChoice($second, 'Nechci to', ['decision' => 'decline']));

    expect(TradesmanTurns::entries($this->scene))->toContain(['text_user', ['text' => 'Nechci to.']])
        ->and($results)->toBe([[AnswerCardTool::NOT_HIS_WORDS, true]])
        ->and(Proposals::load($this->company, $second)->status)->toBe(ProposalStatus::Pending);
});

it('faktura chce podpis podle obsahu: model to vidí v open_proposals, souhlas větou neprojde a nic se nevystaví (review #1812 L1, L3)', function () {
    $draft = Issuing::draft($this->company, [Issuing::freeRow()]);
    $room = CreditNotes::room($this->company, $draft);
    $card = Proposals::approval($this->company, $room, ['type' => IssueInvoiceCommand::NAME, 'input' => InvoiceMessages::cardInput($this->company, $draft)], text: null);

    $model = TradesmanTurns::ask($this->scene, 'Vystav to a pošli.', [sentenceChoice($card, 'Vystav to a pošli', ['decision' => 'approve']), Reply::withText('Potvrď ji na kartě.')]);
    Turns::drainEvents();

    expect(collect(sentenceOpenCards($model))->firstWhere('id', $card))->toMatchArray(['requires_signature' => true, 'answer_choices' => [['decision' => 'approve'], ['decision' => 'decline']]])
        ->and(array_map(fn (array $result) => explode("\n\n", $result[0])[0], ReplyTurns::results($model)))->toBe([AnswerCardTool::SIGNATURE_REQUIRED])
        ->and(Proposals::load($this->company, $card)->status)->toBe(ProposalStatus::Pending)
        ->and(DocumentDrafts::load($this->company, $draft)->state)->toBe(Document::DRAFT);
});

/** Karta „Zákazníkovi bych odpověděla takhle“ (schválení odpovědi zákazníkovi místnosti scény); vrátí její ID. */
function sentenceReplyCard(mixed $test, bool $requiresSignature = false): string
{
    $command = ['type' => 'customer_reply', 'input' => ['initiated_by' => 'tradesman', 'reply' => ['text' => 'Přijdu ve středu v devět.'], 'reply_to_input_id' => null]];

    return Proposals::id(Proposals::raise($test->company, 'approval', ['text' => 'Zákazníkovi bych odpověděla takhle', 'command' => $command], $test->room, requiresSignature: $requiresSignature));
}

/** @return list<string> texty odchozích zpráv zákazníkovi */
function sentenceOutbound(mixed $test): array
{
    return CompanyContext::run($test->company->id, fn () => RoomMessage::query()->where('direction', MessageDirection::Outbound)->pluck('body')->all());
}

/** @return list<string> co Bára řemeslníkovi v rozhovoru napsala */
function sentenceSaid(mixed $test): array
{
    return array_values(array_map(fn (array $entry) => $entry[1]['text'], array_filter(TradesmanTurns::entries($test->scene), fn (array $entry) => $entry[0] === TextAssistantKind::NAME)));
}

/** Karta dohody v jeho rozhovoru: její vyřízení spustí tah v jeho rozhovoru; vrátí její ID. */
function sentenceRuleCard(mixed $test, string $sentence = 'Nabídky urguj až po pěti dnech.'): string
{
    return Proposals::id(Proposals::raise($test->company, 'approval', ['command' => ['type' => AgreeRuleCommand::NAME, 'input' => ['kind' => 'free', 'scope_type' => 'company', 'sentence' => $sentence]]], $test->scene->workerId, key: (string) Str::uuid7(), subjectType: 'conversation'));
}

/** @return list<array<string, mixed>> `open_proposals`, jak je dostal model v prvním promptu tahu */
function sentenceOpenCards(FakeModel $model): array
{
    [, $data] = explode("\n", $model->prompts()[0]->system, 2);

    return json_decode($data, true, flags: JSON_THROW_ON_ERROR)['conversation']['open_proposals'] ?? [];
}

it('karta v jeho rozhovoru, „jo, tou dohodou se řiď“: Bára o ní mlčí a tah smí skončit bez textu, i po opraveném volání (#1812 N2, kolo 3 L1)', function (bool $retried) {
    $card = sentenceRuleCard($this);
    $failed = $retried ? [sentenceChoice($card, 'Schvaluju', ['decision' => 'approve'], 'call_wrong')] : [];

    $model = TradesmanTurns::ask($this->scene, 'Jo, tou dohodou se řiď.', [...$failed, sentenceChoice($card, 'Jo, tou dohodou se řiď', ['decision' => 'approve']), Reply::withText('')]);
    expect(array_last(ReplyTurns::results($model)))->toBe([sprintf(AnswerCardTool::ANSWERED, '{"decision":"approve"}').AnswerCardTool::QUIET, false])
        ->and(ReplyTurns::results($model)[0][1])->toBe($retried)
        ->and(count($model->prompts()))->toBe($retried ? 3 : 2)
        ->and(sentenceSaid($this))->toBe([])
        ->and(Proposals::load($this->company, $card)->status)->toBe(ProposalStatus::Answered);
})->with(['hned' => [false], 'po volání s cizími slovy' => [true]]);

it('bez navazujícího tahu nebo po neprošlé odpovědi tah beze slov neskončí: Bára dostane výtku a odpoví (review #1812 S1, L1, L3)', function (bool $conversationCard, bool $signatureCard) {
    $rule = $conversationCard ? [sentenceChoice(sentenceRuleCard($this), 'schval obě', ['decision' => 'approve'], 'call_rule')] : [];
    $calls = [...$rule, sentenceChoice(sentenceReplyCard($this, requiresSignature: $signatureCard), 'schval obě', ['decision' => 'approve'], 'call_reply')];

    $model = TradesmanTurns::ask($this->scene, 'Jo, schval obě.', [...$calls, Reply::withText(''), Reply::withText('Zapsala jsem to.')]);
    expect($model->remaining())->toBe(0)
        ->and(array_last(array_last($model->prompts())->messages))->toEqual(Message::user(UnfinishedReply::EMPTY_REBUKE))
        ->and(sentenceSaid($this))->toBe(['Zapsala jsem to.']);
})->with([
    'karta z místnosti zákazníka (nic dalšího nepřijde)' => [false, false],
    'odpověď neprošla, karta chce podpis' => [false, true],
    'schval obě: dohoda prošla, druhá chce podpis' => [true, true],
]);
