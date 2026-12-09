<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\StopReason;
use App\Domain\Ai\Text;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\FollowUp\RunFollowUpTurn;
use App\Domain\Assistant\Tools\AnswerCard\AnswerCardTool;
use App\Domain\Assistant\Tools\AnswerCard\Outcome\CardOutcomeWait;
use App\Domain\Assistant\TurnFailed;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Conversation\Kinds\ProposalRef\ProposalEntries;
use App\Domain\Events\CueSubject;
use App\Domain\Events\EventConsumers;
use App\Domain\Events\EventTypes;
use App\Domain\Events\StoredEvent;
use App\Domain\Proposals\Events\ProposalSettled;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\CardOutcomeWaits;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Conversations;
use Tests\Support\Proposals;
use Tests\Support\Proposals\TestCommand;

/*
 * Odpověď větou počká na výsledek karty (#1821, ADR 0049 zásady 2–4): nástroj zapíše odpověď, příkaz karty provede
 * vykonavatel mimo tah (tady konzumenti během čekání nástroje, {@see CardOutcomeWaits}) a výsledek od systému si vezme
 * běžící tah jako vstup. Když se nedočká, řekne „zapsáno, nevím“ a výsledek dostane další tah. Výsledek dostane právě
 * jeden tah. „Teď“ je pondělí 9. 11. 2026 10:00.
 */

uses(CleanDatabase::class);

afterEach(function () {
    Turns::repairInserts();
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
});

/** Jak výsledek nástroje pojmenuje odpověď „potvrdit“ z karty termínu. */
const WAIT_CONFIRM = '{"option":"confirm"}';

/** Zákazník scény `$scene` si v tahu podrží `$slot`; vrátí ID termínu a jeho karty žádosti o termín. */
function waitHeld(Appointments $scene, string $slot = '2026-11-11 09:00'): array
{
    $room = HoldTurns::room($scene);
    FakeModel::swap([HoldTurns::call(HoldTurns::input(Appointments::slot($slot), $scene->jobId)), ReplyTurns::call('Termín jsem podržela, ještě ho ověřím.'), ReplyTurns::checkPasses()]);
    Turns::run($scene->company, $room);
    Turns::drainEvents();
    $appointments = HoldTurns::appointments($scene);
    $appointment = end($appointments)->id;
    $card = CompanyContext::run($scene->company->id, fn () => Proposal::query()->where('payload->kind', 'appointment_request')->where('payload->appointment_id', $appointment)->value('id'));

    return [$appointment, $card];
}

function waitAnswer(string $card, string $said, ?string $option = null): Reply
{
    return Reply::withToolCall(AnswerCardTool::NAME, ['proposal_id' => $card, 'said' => $said, ...($option === null ? [] : ['answer' => ['option' => $option]])], id: 'call_answer');
}

/** Řemeslník napíše `$text`, Bára zavolá `$call` a odpoví `$reply`. */
function waitTurn(mixed $test, string $text, Reply $call, string $reply): FakeModel
{
    // Píše aspoň sekundu po vzniku karty: na kartu ze stejné sekundy odpovídat nemohl (#1854 S1) a hodiny testu stojí.
    $test->travel(1)->seconds();

    return TradesmanTurns::ask($test->scene, $text, [$call, Reply::withText($reply)]);
}

/** @return list<string> výsledky nástrojů posledního volání tahu bez věty o zbylých voláních */
function waitResults(FakeModel $model): array
{
    return array_map(fn (array $result) => explode("\n\n", $result[0])[0], ReplyTurns::results($model));
}

/** Vstupy, které tah dostal za běhu hned po výsledcích nástrojů (#844); `[]`, když žádné. */
function waitArrived(FakeModel $model): array
{
    $turn = array_values(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose === Prompt::PURPOSE_TURN));
    $last = end($turn)->messages[array_key_last(end($turn)->messages)];
    $block = $last->content[0];

    return $block instanceof Text && str_starts_with($block->text, '[') ? json_decode($block->text, true, flags: JSON_THROW_ON_ERROR) : [];
}

/** @return list<string> co Bára řekla v rozhovoru řemeslníka */
function waitSaid(mixed $test): array
{
    return array_values(array_map(fn (array $entry) => $entry[1]['text'], array_filter(TradesmanTurns::entries($test->scene), fn (array $entry) => $entry[0] === 'text_assistant')));
}

/** Job tahu nad jeho rozhovorem, jak ho pustí fronta po záznamu výsledku; vrátí počet volání modelu tahu. */
function waitNextTurn(mixed $test, array $replies = []): int
{
    $model = FakeModel::swap($replies);
    TradesmanTurns::run($test->scene);
    Turns::drainEvents();

    return count(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose === Prompt::PURPOSE_TURN));
}

function waitCommandRuns(mixed $test, string $card): int
{
    return CompanyContext::run($test->company->id, fn () => DB::table('action_invocations')->where('idempotency_key', "proposal:{$card}:command")->count());
}

/** Výsledek karty v jeho rozhovoru: obsah záznamu od systému. */
function waitOutcomeEntry(mixed $test): array
{
    return array_values(array_map(fn (array $entry) => $entry[1], array_filter(TradesmanTurns::entries($test->scene), fn (array $entry) => $entry[0] === 'proposal_outcome')));
}

function waitBumpVersion(string $appointment): void
{
    DB::connection(Connections::OWNER)->table('appointments')->where('id', $appointment)->increment('version');
}

/** Podnět Hlídače z vyřízení karty `$card`, jak by ho vzal konzument podnětů (#1158). */
function waitCue(mixed $test, string $card): ?CueSubject
{
    return CompanyContext::run($test->company->id, function () use ($card): ?CueSubject {
        $row = DB::table('domain_events')->where('aggregate_id', $card)->where('type', (new ProposalSettled)->name())->sole();

        return (new ProposalSettled)->cueSubject(StoredEvent::fromRow($row, app(EventTypes::class)));
    });
}

function waitAnswers(mixed $test, string $card): int
{
    return CompanyContext::run($test->company->id, fn () => DB::table('domain_events')->where('aggregate_id', $card)->where('type', 'proposal.answered')->count());
}

it('„potvrď mu to“: příkaz proběhne jednou, výsledek dostane tentýž tah a Bára odpoví jednou; další job model nezavolá', function () {
    [$appointment, $card] = waitHeld($this->scene);

    $model = waitTurn($this, 'Potvrď mu to.', waitAnswer($card, 'Potvrď mu to', 'confirm'), 'Potvrzeno, zákazník dostal potvrzení.');
    Turns::drainEvents();
    [$arrived] = waitArrived($model);

    expect(waitResults($model))->toBe([sprintf(AnswerCardTool::SETTLED, WAIT_CONFIRM, 'confirm_appointment')])
        ->and($arrived)->toMatchArray(['body' => '', 'outcome' => [...$arrived['outcome'], 'result' => 'answered']])
        ->and($arrived)->not->toHaveKeys(['id', 'from'])
        ->and($arrived['outcome']['appointments'][0]['state'])->toBe('agreed')
        ->and($this->scene->load($appointment)->state)->toBe(AppointmentState::Agreed)
        ->and(waitCommandRuns($this, $card))->toBe(1)
        ->and(waitOutcomeEntry($this))->toBe([['starts_turn' => true]])
        ->and(waitNextTurn($this))->toBe(0)
        ->and(waitSaid($this))->toBe(['Potvrzeno, zákazník dostal potvrzení.']);
});

it('vykonavatel to do stropu nestihne: „zapsáno, nevím“ a výsledek řekne další tah, jednou', function () {
    CardOutcomeWaits::stalled();
    [$appointment, $card] = waitHeld($this->scene);

    $this->travel(1)->seconds();
    $model = TradesmanTurns::ask($this->scene, 'Potvrď mu to.', [waitAnswer($card, 'Potvrď mu to', 'confirm'), Reply::withText('Zapsala jsem to, výsledek ti řeknu.')]);
    $pending = waitResults($model);
    $arrivedInTurn = waitArrived($model);
    Turns::drainEvents();
    $next = FakeModel::swap([Reply::withText('Termín je potvrzený.')]);
    TradesmanTurns::run($this->scene);
    $input = json_decode(Turns::inputsOf($next->prompts()[0]), true, flags: JSON_THROW_ON_ERROR);

    expect($pending)->toBe([sprintf(AnswerCardTool::PENDING, WAIT_CONFIRM)])
        ->and($arrivedInTurn)->toBe([])
        ->and(CardOutcomeWaits::$waits)->toBe(2)
        ->and($input)->toHaveCount(1)
        ->and($input[0]['outcome']['result'])->toBe('answered')
        ->and($this->scene->load($appointment)->state)->toBe(AppointmentState::Agreed)
        ->and(waitCommandRuns($this, $card))->toBe(1)
        ->and(waitNextTurn($this))->toBe(0)
        ->and(waitSaid($this))->toBe(['Zapsala jsem to, výsledek ti řeknu.', 'Termín je potvrzený.']);
});

it('výsledek dorazí se stropem: nástroj se podívá ještě jednou, tentýž tah ho vezme a další job model nezavolá', function () {
    CardOutcomeWaits::tooLate();
    [, $card] = waitHeld($this->scene);

    $model = waitTurn($this, 'Potvrď mu to.', waitAnswer($card, 'Potvrď mu to', 'confirm'), 'Potvrzeno.');
    Turns::drainEvents();

    expect(waitResults($model))->toBe([sprintf(AnswerCardTool::SETTLED, WAIT_CONFIRM, 'confirm_appointment')])
        ->and(CardOutcomeWaits::$waits)->toBe(2)
        ->and(array_column(array_column(waitArrived($model), 'outcome'), 'result'))->toBe(['answered'])
        ->and(waitNextTurn($this))->toBe(0)
        ->and(waitSaid($this))->toBe(['Potvrzeno.']);
});

it('příkaz skončí neprovedením: tah dostane failed_decision s důvodem, Bára to řekne jednou a podnět Hlídače nevznikne', function () {
    [$appointment, $card] = waitHeld($this->scene);
    [$other, $tapped] = waitHeld($this->scene->otherCustomer('602333444'), '2026-11-13 09:00');
    waitBumpVersion($appointment);
    waitBumpVersion($other);
    Proposals::answer($this->company, $this->scene->workerId, $tapped, ['option' => 'confirm']);

    $model = waitTurn($this, 'Potvrď mu to.', waitAnswer($card, 'Potvrď mu to', 'confirm'), 'Nepovedlo se, termín se mezitím změnil.');
    Turns::drainEvents();
    $inputs = waitArrived($model);
    [$arrived] = $inputs;

    expect(waitResults($model))->toBe([sprintf(AnswerCardTool::SETTLED, WAIT_CONFIRM, 'confirm_appointment')])
        ->and(Proposals::load($this->company, $card)->outcome)->toBe(SettlementOutcome::Failed)
        // Tentýž tah vzal oba výsledky: kartu, na kterou odpověděl (`conversation`), i ťuknutou `$tapped` (`card`), obě `failed`.
        ->and($inputs)->toHaveCount(2)
        ->and(array_column(array_column($inputs, 'outcome'), 'answered_via'))->toEqualCanonicalizing(['conversation', 'card'])
        ->and(array_column(array_column($inputs, 'outcome'), 'result'))->toBe(['failed', 'failed'])
        ->and($arrived['from'])->toBe('failed_decision')
        ->and($arrived['in_reply_to']['failure_reason'])->toBeString()->not->toBe('')
        ->and($arrived['outcome']['result'])->toBe('failed')
        ->and(waitCommandRuns($this, $card))->toBe(1)
        ->and(waitNextTurn($this))->toBe(0)
        ->and(waitSaid($this))->toBe(['Nepovedlo se, termín se mezitím změnil.'])
        // Jedna karta, jedna reakce (#1177): výsledek řekne tah, podnět ne. Selhání po ťuknutí taky (#1819, dřív podnět):
        // vezme ho tentýž tah, a proto další job nic nenajde.
        ->and(waitCue($this, $card))->toBeNull()
        ->and(Proposals::load($this->company, $tapped)->outcome)->toBe(SettlementOutcome::Failed)
        ->and(waitCue($this, $tapped))->toBeNull()
        ->and(count(array_filter(waitOutcomeEntry($this), fn (array $body) => $body === ['starts_turn' => true])))->toBe(2);
});

it('jeho vlastní slova (karta bez příkazu): zapsáno, termín se nezměnil, slova se zákazníkovi předají jednou a Bára odpoví jednou', function () {
    [$appointment, $card] = waitHeld($this->scene);
    $words = 'Dej mu radši čtvrtek v devět.';

    $model = waitTurn($this, $words, waitAnswer($card, $words), 'Zapsala jsem, že chceš čtvrtek.');
    Turns::drainEvents();

    expect(waitResults($model))->toBe([sprintf(AnswerCardTool::SETTLED_RELAYED, AnswerCardTool::OWN_WORDS)])
        ->and(waitArrived($model))->toHaveCount(1)
        ->and(Queue::pushed(RunFollowUpTurn::class, fn (RunFollowUpTurn $job) => $job->proposalId === $card))->toHaveCount(1)
        // Podnět po odpovědi předávané zákazníkovi (#1218) zůstává: budí zapamatování po předání, ne výsledek karty.
        ->and(waitCue($this, $card))->not->toBeNull()
        ->and(waitCommandRuns($this, $card))->toBe(0)
        ->and($this->scene->load($appointment)->state)->toBe(AppointmentState::AwaitingTradesman)
        ->and(waitNextTurn($this))->toBe(0)
        ->and(waitSaid($this))->toBe(['Zapsala jsem, že chceš čtvrtek.']);
});

it('ťuknutí na jinou kartu během čekání: tah vezme výsledek své odpovědi, ťuknutí tah nespustí a Bára odpoví jednou', function () {
    [, $card] = waitHeld($this->scene);
    [$other, $tapped] = waitHeld($this->scene->otherCustomer('602333444'), '2026-11-13 09:00');
    CardOutcomeWaits::worker(fn () => Proposals::answer($this->company, $this->scene->workerId, $tapped, ['option' => 'confirm']));

    $model = waitTurn($this, 'Potvrď mu to.', waitAnswer($card, 'Potvrď mu to', 'confirm'), 'Středu jsem potvrdila.');
    Turns::drainEvents();

    // Úspěch po ťuknutí na kartu z místnosti tah nespouští (#802): vstupem je jen výsledek odpovědi větou.
    expect(waitResults($model))->toBe([sprintf(AnswerCardTool::SETTLED, WAIT_CONFIRM, 'confirm_appointment')])
        ->and($this->scene->load($other)->state)->toBe(AppointmentState::Agreed)
        ->and(array_map(fn (array $input) => $input['outcome']['appointments'][0]['appointment_id'], waitArrived($model)))->not->toContain($other)->toHaveCount(1)
        ->and(waitOutcomeEntry($this))->toBe([['starts_turn' => true], []])
        ->and(waitNextTurn($this))->toBe(0)
        ->and(waitSaid($this))->toBe(['Středu jsem potvrdila.']);
});

it('firma s odloženým zpracováním: nečeká a řekne „zapsáno, nevím“', function () {
    [, $card] = waitHeld($this->scene);
    $seq = DB::connection(Connections::OWNER)->table('domain_events')->where('company_id', $this->company->id)->max('seq');
    DB::connection(Connections::OWNER)->table('event_consumer_blocks')->insert([
        'id' => (string) Str::uuid7(), 'company_id' => $this->company->id, 'consumer' => app(ProposalEntries::class)->name(),
        'last_seq' => $seq, 'failed_seq' => $seq, 'failures' => 1, 'retry_at' => now()->addHour(), 'created_at' => now(), 'updated_at' => now(),
    ]);

    $model = waitTurn($this, 'Potvrď mu to.', waitAnswer($card, 'Potvrď mu to', 'confirm'), 'Zapsala jsem to.');

    expect(waitResults($model))->toBe([sprintf(AnswerCardTool::PENDING, WAIT_CONFIRM)])
        ->and(CardOutcomeWaits::$waits)->toBe(0);
});

it('skutečné čekání bez workeru skončí na stropu a řekne „zapsáno, nevím“', function () {
    CardOutcomeWaits::real();
    [, $card] = waitHeld($this->scene);

    $started = hrtime(true);
    $model = waitTurn($this, 'Potvrď mu to.', waitAnswer($card, 'Potvrď mu to', 'confirm'), 'Zapsala jsem to.');

    expect(waitResults($model))->toBe([sprintf(AnswerCardTool::PENDING, WAIT_CONFIRM)])
        ->and((hrtime(true) - $started) / 1e9)->toBeGreaterThanOrEqual(CardOutcomeWait::SECONDS);
});

it('pád před zápisem výsledku nástroje: obnovený tah odpověď nezapíše podruhé a výsledek vezme jednou', function () {
    [$appointment, $card] = waitHeld($this->scene);
    $model = FakeModel::swap([waitAnswer($card, 'Potvrď mu to', 'confirm'), Reply::withText('Potvrzeno.')]);
    $this->travel(1)->seconds();
    Conversations::append($this->scene->tradesman(), $this->scene->workerId, 'text_user', ['text' => 'Potvrď mu to.']);
    Turns::breakInserts('assistant_turn_steps', 'tool_result');

    expect(fn () => TradesmanTurns::run($this->scene))->toThrow(TurnFailed::class);
    Turns::repairInserts();
    TradesmanTurns::run($this->scene);
    Turns::drainEvents();

    expect(waitResults($model))->toBe([sprintf(AnswerCardTool::SETTLED, WAIT_CONFIRM, 'confirm_appointment')])
        ->and(waitArrived($model))->toHaveCount(1)
        ->and(waitAnswers($this, $card))->toBe(1)
        ->and(waitCommandRuns($this, $card))->toBe(1)
        ->and(waitOutcomeEntry($this))->toBe([['starts_turn' => true]])
        ->and($this->scene->load($appointment)->state)->toBe(AppointmentState::Agreed)
        ->and(waitNextTurn($this))->toBe(0)
        ->and(waitSaid($this))->toBe(['Potvrzeno.']);
});

it('dvě karty v jedné odpovědi modelu: obě se vyřídí, tah vezme oba výsledky a Bára odpoví jednou', function () {
    [$first, $card] = waitHeld($this->scene);
    [$second, $other] = waitHeld($this->scene->otherCustomer('602333444'), '2026-11-13 09:00');
    $both = new Reply([
        new ToolCall('call_first', AnswerCardTool::NAME, json_encode(['proposal_id' => $card, 'said' => 'Potvrď oba', 'answer' => ['option' => 'confirm']], JSON_THROW_ON_ERROR)),
        new ToolCall('call_second', AnswerCardTool::NAME, json_encode(['proposal_id' => $other, 'said' => 'Potvrď oba', 'answer' => ['option' => 'confirm']], JSON_THROW_ON_ERROR)),
    ], StopReason::ToolCall);

    $model = waitTurn($this, 'Potvrď oba.', $both, 'Oba termíny jsem potvrdila.');
    Turns::drainEvents();

    expect(waitResults($model))->toBe(array_fill(0, 2, sprintf(AnswerCardTool::SETTLED, WAIT_CONFIRM, 'confirm_appointment')))
        ->and(array_map(fn (array $input) => $input['outcome']['appointments'][0]['appointment_id'], waitArrived($model)))->toEqualCanonicalizing([$first, $second])
        ->and($this->scene->load($first)->state)->toBe(AppointmentState::Agreed)
        ->and($this->scene->load($second)->state)->toBe(AppointmentState::Agreed)
        ->and(waitNextTurn($this))->toBe(0)
        ->and(waitSaid($this))->toBe(['Oba termíny jsem potvrdila.']);
});

it('řemeslník během čekání napíše další zprávu: tah ji dostane spolu s výsledkem a Bára odpoví jednou', function () {
    [, $card] = waitHeld($this->scene);
    $more = 'A připomeň mu, ať tam je včas.';
    CardOutcomeWaits::worker(fn () => Conversations::append($this->scene->tradesman(), $this->scene->workerId, 'text_user', ['text' => $more]));

    $model = waitTurn($this, 'Potvrď mu to.', waitAnswer($card, 'Potvrď mu to', 'confirm'), 'Potvrzeno a připomenu mu to.');
    Turns::drainEvents();
    $arrived = waitArrived($model);

    expect(waitResults($model))->toBe([sprintf(AnswerCardTool::SETTLED, WAIT_CONFIRM, 'confirm_appointment')])
        ->and($arrived)->toHaveCount(2)
        ->and(array_column($arrived, 'body'))->toContain($more)
        ->and(array_column(array_filter(array_column($arrived, 'outcome')), 'result'))->toBe(['answered'])
        ->and(waitNextTurn($this))->toBe(0)
        ->and(waitSaid($this))->toBe(['Potvrzeno a připomenu mu to.']);
});

/**
 * Karta z jeho rozhovoru (#1809): vznikla v doběhlém tahu nad jeho rozhovorem. Její vyřízení zapíše do rozhovoru
 * výsledek od systému, ne větu za něj (#1828). Vrátí její ID.
 */
function waitConversationCard(mixed $test, string $type, array $payload): string
{
    TradesmanTurns::ask($test->scene, 'Pošli Novákovi potvrzení.', [Reply::withText('Dám ti to ke schválení.')]);
    Turns::drainEvents();
    $turn = collect(Turns::all($test->company))->last()->id;
    $card = Proposals::id(Proposals::send($test->company, Proposals::make($type, $payload, Proposals::room($test->company), turnId: $turn)));
    Turns::drainEvents();
    TestCommand::$executed = [];

    return $card;
}

it('karta z jeho rozhovoru odpovězená větou: výsledek dostane tentýž tah, Bára odpoví jednou a další job model nezavolá (#1809)', function (string $type, array $payload, array $call, string $result, string $answer, int $runs, SettlementOutcome $outcome) {
    $card = waitConversationCard($this, $type, $payload);

    $model = waitTurn($this, 'Jo, ať je to vyřízené.', Reply::withToolCall(AnswerCardTool::NAME, ['proposal_id' => $card, ...$call], id: 'call_answer'), 'Vyřízeno.');
    Turns::drainEvents();
    $arrived = waitArrived($model);

    // Výsledek od systému, ne věta za něj (#1828): odpověď a cestu nese výtah výsledku.
    expect(waitResults($model))->toBe([$result])
        ->and(array_column($arrived, 'body'))->toBe([''])
        ->and($arrived[0]['outcome'] ?? [])->toMatchArray(['answer' => $answer, 'answered_via' => 'conversation'])
        ->and(Proposals::load($this->company, $card)->outcome)->toBe($outcome)
        ->and(TestCommand::$executed)->toHaveCount($runs)
        ->and(waitNextTurn($this))->toBe(0)
        ->and(waitSaid($this))->toBe(['Dám ti to ke schválení.', 'Vyřízeno.']);
})->with([
    'schválení, „jo“' => ['approval', ['text' => 'Poslat Novákovi potvrzení?', 'command' => ['type' => 'test_command', 'input' => []]],
        ['said' => 'Jo', 'answer' => ['decision' => 'approve']], sprintf(AnswerCardTool::SETTLED, '{"decision":"approve"}', 'test_command'), 'Schváleno, je to hotové.', 1, SettlementOutcome::Approved],
    'schválení, které neprojde' => ['approval', ['text' => 'Poslat Novákovi potvrzení?', 'command' => ['type' => 'test_command', 'input' => ['fail' => true]]],
        ['said' => 'Jo', 'answer' => ['decision' => 'approve']], sprintf(AnswerCardTool::SETTLED, '{"decision":"approve"}', 'test_command'), 'Schváleno, ale nešlo to: Testovací příkaz odmítnut.', 1, SettlementOutcome::Failed],
    'odmítnutí' => ['approval', ['text' => 'Poslat Novákovi potvrzení?', 'command' => ['type' => 'test_command', 'input' => []]],
        ['said' => 'ať je to vyřízené', 'answer' => ['decision' => 'decline']], sprintf(AnswerCardTool::SETTLED_WITHOUT_COMMAND, '{"decision":"decline"}'), 'Nechci to.', 0, SettlementOutcome::Declined],
    'otázka s možnostmi, možnost' => ['question', ['kind' => 'text', 'text' => 'Mám to vyřídit hned?', 'options' => ['hned', 'zítra']],
        ['said' => 'Jo, ať je to vyřízené', 'answer' => ['option' => 'hned']], sprintf(AnswerCardTool::SETTLED_WITHOUT_COMMAND, '{"option":"hned"}'), 'hned', 0, SettlementOutcome::Answered],
    'otázka s možnostmi, vlastní slova' => ['question', ['kind' => 'text', 'text' => 'Mám to vyřídit hned?', 'options' => ['hned', 'zítra']],
        ['said' => 'ať je to vyřízené'], sprintf(AnswerCardTool::SETTLED_WITHOUT_COMMAND, AnswerCardTool::OWN_WORDS), 'ať je to vyřízené', 0, SettlementOutcome::Answered],
]);

it('karta z jeho rozhovoru, vykonavatel to do stropu nestihne: „zapsáno, nevím“ a výsledek dostane další tah, jednou (#1809)', function () {
    $card = waitConversationCard($this, 'approval', ['text' => 'Poslat Novákovi potvrzení?', 'command' => ['type' => 'test_command', 'input' => []]]);
    CardOutcomeWaits::stalled();

    $model = waitTurn($this, 'Jo, pošli to.', Reply::withToolCall(AnswerCardTool::NAME, ['proposal_id' => $card, 'said' => 'Jo, pošli to', 'answer' => ['decision' => 'approve']], id: 'call_answer'), 'Zapsala jsem to.');
    $pending = waitResults($model);
    Turns::drainEvents();
    $next = FakeModel::swap([Reply::withText('Poslala jsem to.')]);
    TradesmanTurns::run($this->scene);
    $input = json_decode(Turns::inputsOf($next->prompts()[0]), true, flags: JSON_THROW_ON_ERROR);

    expect($pending)->toBe([sprintf(AnswerCardTool::PENDING, '{"decision":"approve"}')])
        ->and(waitArrived($model))->toBe([])
        ->and(array_column($input, 'body'))->toBe([''])
        ->and($input[0]['outcome'] ?? [])->toMatchArray(['answer' => 'Schváleno, je to hotové.', 'answered_via' => 'conversation', 'result' => 'approved'])
        ->and(TestCommand::$executed)->toHaveCount(1)
        ->and(waitNextTurn($this))->toBe(0)
        ->and(waitSaid($this))->toBe(['Dám ti to ke schválení.', 'Zapsala jsem to.', 'Poslala jsem to.']);
});

it('karta z jeho rozhovoru, jejíž odpověď zprávou není (žádost o termín): na výsledek čeká jen tah, který odpověděl (dřív TODO(#1809))', function () {
    [$appointment, $held] = waitHeld($this->scene);
    $payload = Proposals::load($this->company, $held)->payload;
    $card = waitConversationCard($this, 'question', $payload);

    $model = waitTurn($this, 'Potvrď mu to.', waitAnswer($card, 'Potvrď mu to', 'confirm'), 'Potvrzeno.');
    Turns::drainEvents();
    $arrived = waitArrived($model);

    expect(waitResults($model))->toBe([sprintf(AnswerCardTool::SETTLED, WAIT_CONFIRM, 'confirm_appointment')])
        ->and(array_column($arrived, 'body'))->toBe([''])
        ->and($arrived[0]['outcome'] ?? [])->toMatchArray(['answered_via' => 'conversation'])
        ->and($this->scene->load($appointment)->state)->toBe(AppointmentState::Agreed)
        ->and(waitNextTurn($this))->toBe(0)
        ->and(waitSaid($this))->toBe(['Dám ti to ke schválení.', 'Potvrzeno.']);
});

it('karta z jeho rozhovoru, jejíž odpověď zprávou není, po ťuknutí neprojde: Bára to řekne jednou a podnět Hlídače nevznikne (#1819)', function () {
    [$appointment, $held] = waitHeld($this->scene);
    $card = waitConversationCard($this, 'question', Proposals::load($this->company, $held)->payload);
    waitBumpVersion($appointment);

    Proposals::answer($this->company, $this->scene->workerId, $card, ['option' => 'confirm']);
    Turns::drainEvents();

    expect(Proposals::load($this->company, $card)->outcome)->toBe(SettlementOutcome::Failed)
        ->and(waitOutcomeEntry($this))->toBe([['starts_turn' => true]])
        ->and(waitCue($this, $card))->toBeNull()
        ->and(waitNextTurn($this, [Reply::withText('Termín se mezitím změnil, potvrzení neprošlo.')]))->toBe(1)
        ->and(waitNextTurn($this))->toBe(0)
        ->and(waitSaid($this))->toBe(['Dám ti to ke schválení.', 'Termín se mezitím změnil, potvrzení neprošlo.']);
});
