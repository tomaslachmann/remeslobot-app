<?php

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\Result;
use App\Domain\Actions\Risk\RequestUntilGranted\RequestUntilGranted;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\Text;
use App\Domain\Appointments\Actions\HoldAppointment;
use App\Domain\Assistant\Subjects\Conversation\CardAnswers;
use App\Domain\Assistant\Tools\CancelAppointment\CancelAppointmentTool;
use App\Domain\Assistant\Tools\CardByAgreement\CardByAgreement;
use App\Domain\Assistant\Tools\OfferAppointment\OfferAppointmentTool;
use App\Domain\Assistant\TurnFailed;
use App\Domain\Calendar\AppointmentKind;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Conversation\ConversationEntry;
use App\Domain\Proposals\Actions\AnswerCardByAgreement;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\DeferredCommands;
use App\Domain\Proposals\Commands\GrantedByAgreement;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalsServiceProvider;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\CommandCall;
use App\Domain\Proposals\Types\PayloadSchema;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Proposals\Types\Question\QuestionContentModule;
use App\Domain\Proposals\Types\Question\QuestionContents;
use App\Domain\Rooms\Outbound\TemplateAreas\Appointments\InAppointmentsArea;
use App\Domain\Rules\Actions\EndRule;
use App\Domain\Rules\Defaults\DefaultAgreements;
use App\Domain\Rules\Kinds\Autonomy\AutonomyKind;
use App\Domain\Rules\Scopes\Person\PersonScopeType;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use App\Support\Tenancy\UserContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\CardOutcomeWaits;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Conversations;
use Tests\Support\Outbound;
use Tests\Support\Proposals;
use Tests\Support\Proposals\ChainStepCommand;
use Tests\Support\Rules;

/*
 * Kartu z pokynu řemeslníka schválí dohoda (#1613 část C, story #1819; zakladatel 8. 12. 2026: úkony termínů z pokynu
 * řemeslníka „Vše do termínů (Doporučeno)“, cesta „Kartu schválí dohoda (Doporučeno)“). Bára založí stejnou kartu jako
 * dnes; s platnou dohodou o termínech ji hned schválí dohoda a vykonavatel provede tentýž řetěz jako po ťuknutí. Výchozí
 * dohody nové firmy (`DefaultAgreements`) s produkční vazbou povolení (`AutonomyRules`), přes šev tahu řemeslníka s fake
 * modelem; vykonavatel doběhne během čekání nástroje ({@see CardOutcomeWaits}). „Teď“ je pondělí 9. 11. 2026 10:00.
 *
 * | situace | výsledek |
 * |---|---|
 * | „zeptej se jí na středu v 9“ / „zruš mu středu“ s výchozí dohodou nebo s dohodou jen pro tohoto zákazníka | karta vyřízená dohodou, řetěz jako po ťuknutí, výsledek dostane tentýž tah, další tah nevznikne |
 * | totéž bez výchozích dohod, s ukončenou dohodou, s dohodou změněnou na „zeptej se“, u zákazníka „mluvím jen já“, s dohodou jen pro jiného zákazníka | karta čeká na řemeslníka, beze změny |
 * | provedení po schválení dohodou selže (čas mezitím obsazený) | neprovedení jako po ťuknutí, zákazníkovi nic |
 * | vykonavatel do stropu čekání nedoběhne; obnovený tah | „vyřizuji“, karta zodpovězená jednou, výsledek spustí jeden další tah; druhá odpověď nevznikne |
 * | karta, která s termínem nesouvisí (otázka, schválení zprávy, řetěz bez kroku termínu) | dohoda o termínech ji neschválí (`not_granted`) |
 * | k úkonu termínu vede jen možnost, která souhlas není; akce bez deklarace zákazníka | dohoda kartu neschválí (`not_granted`) |
 * | odpověď zapsaná dohodou | výsledek od systému není jeho výrok (`said_on_card`), `answered_via` je dohoda |
 */

uses(CleanDatabase::class);

afterEach(fn () => Turns::repairInserts());

beforeEach(function () {
    Proposals::registerTestModules();
    CardOutcomeWaits::install();
    TradesmanTurns::install();
    Queue::fake();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
});

/**
 * Scéna tahu řemeslníka; firma s výchozími dohodami (`$agreements` = 'defaults'), bez nich ('none'), s ukončenými ('ended'),
 * s dohodou o termínech, kterou řemeslník změnil na „zeptej se“ ('forbidden'), s výchozími dohodami a zákazníkem
 * „mluvím jen já“ ('silent'), nebo s ukončenými dohodami firmy a dohodou o termínech jen pro jiného zákazníka
 * ('other_customer') či jen pro zákazníka scény ('this_customer').
 */
function byAgreementScene(string $agreements = 'defaults'): Appointments
{
    $scene = Appointments::scene();
    $agreed = [];
    foreach ($agreements === 'none' ? [] : app(DefaultAgreements::class)->forNewCompany() as $agreement) {
        $agreed[Rules::id(CompanyActions::run($scene->company, $agreement, actor: $scene->tradesman()))] = $agreement;
    }
    // Dohoda platí aspoň chvíli: ukončení ani nahrazení ve stejném okamžiku verze dohody nedovolí.
    test()->travel(1)->minutes();
    $ended = in_array($agreements, ['ended', 'other_customer', 'this_customer'], true);
    foreach ($ended || $agreements === 'forbidden' ? $agreed : [] as $id => $agreement) {
        Appointments::ok($ended
            ? CompanyActions::run($scene->company, new EndRule($id), actor: $scene->tradesman())
            : Rules::agree($scene->company, $agreement->kind, 'company', null, Rules::COMPOSED, [...$agreement->params, 'level' => AutonomyKind::ASK], supersedes: $id));
    }
    $person = ['other_customer' => fn () => $scene->otherCustomer()->customerId, 'this_customer' => fn () => $scene->customerId][$agreements] ?? null;
    if ($person !== null) {
        Appointments::ok(Rules::agree($scene->company, AutonomyKind::NAME, PersonScopeType::NAME, $person(), Rules::COMPOSED, ['level' => AutonomyKind::DO_AND_TELL, 'area' => 'appointments']));
    }
    if ($agreements === 'silent') {
        Outbound::silent($scene->company, $scene->customerId);
    }
    Turns::drainEvents();
    BlindFake::knows($scene->jobId, 'zakázka z přípravy testu; vyhledání, ze kterého by ji Bára měla, test vynechává');

    return $scene;
}

/**
 * Pokyn řemeslníka a volání nástroje: `offer` nabídne středu 9:00, `cancel` zruší domluvený termín ve středu 9:00 (vznikne
 * tady). Vrátí text pokynu, jméno nástroje a vstup bez tvrzení.
 *
 * @return array{string, string, array<string, mixed>}
 */
function byAgreementCall(Appointments $scene, string $action): array
{
    if ($action === 'offer') {
        return ['Dej Horákové středu v 9 na zaměření, zeptej se jí.', OfferAppointmentTool::NAME, ['said' => 'zeptej se jí', 'job_id' => $scene->jobId, 'kind' => 'survey',
            'parts' => [['date' => '2026-11-11', 'from_time' => '09:00', 'to_time' => null]], 'text' => 'Dobrý den, hodilo by se vám zaměření {time:1}?']];
    }
    $id = $scene->agreed(Appointments::slot('2026-11-11 09:00'));
    HoldTurns::consumers();
    Turns::drainEvents();
    BlindFake::knows($id, 'termín z přípravy testu; čtení dne, ze kterého by ho Bára měla, test vynechává');

    return ['Nováka ve středu zruš, nestihnu to.', CancelAppointmentTool::NAME, ['said' => 'zruš', 'appointment_id' => $id, 'text' => 'Dobrý den, {time:1} to bohužel nestihnu, termín ruším. Omlouvám se.']];
}

/** Řemeslník dá pokyn `$action`, Bára zavolá nástroj a odpoví; vrátí model tahu. */
function byAgreementTurn(Appointments $scene, string $action): FakeModel
{
    [$text, $tool, $input] = byAgreementCall($scene, $action);
    $call = fn () => Reply::withToolCall($tool, [...$input, 'claims' => TradesmanTurns::saidClaims($scene)], id: 'call_by_agreement');
    $model = TradesmanTurns::ask($scene, $text, [$call, ReplyTurns::checkPasses(), Reply::withText('Hotovo.')]);
    Turns::drainEvents();

    return $model;
}

/** První odstavec výsledku nástroje. */
function byAgreementResult(FakeModel $model): string
{
    [[$result]] = ReplyTurns::results($model);

    return explode("\n\n", $result)[0];
}

/** Vstupy, které tah dostal za běhu po výsledku nástroje (#844); `[]`, když žádné. */
function byAgreementArrived(FakeModel $model): array
{
    $turn = array_values(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose === Prompt::PURPOSE_TURN));
    $messages = end($turn)->messages;
    $block = $messages[array_key_last($messages)]->content[0];

    return $block instanceof Text && str_starts_with($block->text, '[') ? json_decode($block->text, true, flags: JSON_THROW_ON_ERROR) : [];
}

function byAgreementCard(Appointments $scene): Proposal
{
    return CompanyContext::run($scene->company->id, fn () => Proposal::query()->where('type', 'approval')->sole());
}

/** Další job tahu nad jeho rozhovorem: kolikrát zavolá model (výsledek už dostal tah, který kartu založil). */
function byAgreementNextTurn(Appointments $scene): int
{
    $model = FakeModel::swap([]);
    TradesmanTurns::run($scene);

    return count(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose === Prompt::PURPOSE_TURN));
}

it('řemeslník: s platnou dohodou kartu nabídky času i zrušení hned schválí dohoda, řetěz proběhne jako po ťuknutí a výsledek dostane tentýž tah', function (string $action, AppointmentState $state, string $agreements) {
    $scene = byAgreementScene($agreements);

    $model = byAgreementTurn($scene, $action);
    $arrived = byAgreementArrived($model);
    $card = byAgreementCard($scene);

    expect(byAgreementResult($model))->toBe(CardByAgreement::REPORTED)
        ->and($card->status)->toBe(ProposalStatus::Answered)
        ->and($card->answered_by)->toBe(strtolower($scene->workerId))
        ->and($card->answer)->toMatchArray(['decision' => 'approve', 'by_agreement' => true, 'awaited_in_turn' => true])
        ->and(HoldTurns::appointments($scene)[0]->state)->toBe($state)
        ->and(TradesmanTurns::outbound($scene->company))->toBe(1)
        ->and($arrived)->toHaveCount(1)
        ->and($arrived[0])->not->toHaveKeys(['id', 'from'])
        ->and($arrived[0]['outcome'])->toMatchArray(['answered_via' => 'agreement', 'result' => 'approved'])
        ->and(byAgreementNextTurn($scene))->toBe(0);
})->with(['nabídka času' => ['offer', AppointmentState::AwaitingCustomer], 'zrušení termínu' => ['cancel', AppointmentState::Cancelled]])
    ->with(['výchozí dohoda firmy' => 'defaults', 'dohoda jen pro tohoto zákazníka, dohoda firmy ukončená' => 'this_customer']);

it('bez platné dohody o termínech pro tohoto zákazníka karta čeká na řemeslníka jako dnes', function (string $action, string $agreements, string $ready, int $appointments) {
    $scene = byAgreementScene($agreements);

    $model = byAgreementTurn($scene, $action);

    expect(byAgreementResult($model))->toBe($ready)
        ->and(byAgreementCard($scene)->status)->toBe(ProposalStatus::Pending)
        ->and(byAgreementArrived($model))->toBe([])
        ->and(array_map(fn ($appointment) => $appointment->state, HoldTurns::appointments($scene)))->toBe(array_fill(0, $appointments, AppointmentState::Agreed))
        ->and(TradesmanTurns::outbound($scene->company))->toBe(0);
})->with([
    'nabídka, bez výchozích dohod' => ['offer', 'none', OfferAppointmentTool::READY, 0],
    'nabídka, ukončená dohoda' => ['offer', 'ended', OfferAppointmentTool::READY, 0],
    'nabídka, dohoda změněná na „zeptej se“' => ['offer', 'forbidden', OfferAppointmentTool::READY, 0],
    'zrušení, bez výchozích dohod' => ['cancel', 'none', CancelAppointmentTool::READY, 1],
    'zrušení, ukončená dohoda' => ['cancel', 'ended', CancelAppointmentTool::READY, 1],
    'zrušení, dohoda změněná na „zeptej se“' => ['cancel', 'forbidden', CancelAppointmentTool::READY, 1],
    'nabídka, zákazník „mluvím jen já“' => ['offer', 'silent', OfferAppointmentTool::READY, 0],
    'zrušení, zákazník „mluvím jen já“' => ['cancel', 'silent', CancelAppointmentTool::READY, 1],
    'nabídka, dohoda jen pro jiného zákazníka a dohoda firmy ukončená' => ['offer', 'other_customer', OfferAppointmentTool::READY, 0],
    'zrušení, dohoda jen pro jiného zákazníka a dohoda firmy ukončená' => ['cancel', 'other_customer', CancelAppointmentTool::READY, 1],
]);

it('provedení po schválení dohodou selže (čas mezitím zabral jiný domluvený termín): neprovedení jako po ťuknutí a zákazníkovi nic', function () {
    $scene = byAgreementScene();
    $other = $scene->otherCustomer();
    CardOutcomeWaits::worker(fn () => $other->agreed(Appointments::slot('2026-11-11 09:00')));

    $model = byAgreementTurn($scene, 'offer');
    $arrived = byAgreementArrived($model);

    expect(byAgreementResult($model))->toBe(CardByAgreement::REPORTED)
        ->and($arrived)->toHaveCount(1)
        ->and($arrived[0]['outcome'])->toMatchArray(['answered_via' => 'agreement', 'result' => 'failed'])
        ->and(array_filter(HoldTurns::appointments($scene), fn ($appointment) => $appointment->job_id === $scene->jobId))->toBe([])
        ->and(TradesmanTurns::outbound($scene->company))->toBe(0);
});

it('vykonavatel do stropu čekání nedoběhne: „vyřizuji“, karta zodpovězená jednou a výsledek spustí právě jeden další tah', function () {
    $scene = byAgreementScene();
    CardOutcomeWaits::stalled();

    $model = byAgreementTurn($scene, 'offer');
    $card = byAgreementCard($scene);
    $next = FakeModel::swap([Reply::withText('Nabídla jsem jí středu.')]);
    TradesmanTurns::run($scene);
    $input = json_decode(Turns::inputsOf($next->prompts()[0]), true, flags: JSON_THROW_ON_ERROR);

    expect(byAgreementResult($model))->toBe(CardByAgreement::PENDING)
        ->and(byAgreementArrived($model))->toBe([])
        ->and(byAgreementAnswers($scene, $card->id))->toBe(1)
        ->and($card->answer)->toMatchArray(['by_agreement' => true, 'awaited_in_turn' => true])
        ->and($input[0]['outcome'] ?? [])->toMatchArray(['answered_via' => 'agreement', 'result' => 'approved'])
        ->and(TradesmanTurns::outbound($scene->company))->toBe(1)
        ->and(byAgreementNextTurn($scene))->toBe(0);
});

it('obnovený tah se stejným klíčem: druhou odpověď dohodou nezapíše a jen znovu počká na výsledek', function () {
    $scene = byAgreementScene();
    [$text, $tool, $input] = byAgreementCall($scene, 'offer');
    Conversations::append($scene->tradesman(), $scene->workerId, 'text_user', ['text' => $text]);
    $model = FakeModel::swap([Reply::withToolCall($tool, [...$input, 'claims' => TradesmanTurns::saidClaims($scene)], id: 'call_by_agreement'), ReplyTurns::checkPasses(), Reply::withText('Hotovo.')]);
    Turns::breakInserts('assistant_turn_steps', 'tool_result');

    expect(fn () => TradesmanTurns::run($scene))->toThrow(TurnFailed::class);
    Turns::repairInserts();
    CardOutcomeWaits::$waits = 0;
    TradesmanTurns::run($scene);
    Turns::drainEvents();
    $card = byAgreementCard($scene);

    expect(byAgreementResult($model))->toBe(CardByAgreement::REPORTED)
        ->and(CardOutcomeWaits::$waits)->toBeGreaterThan(0)
        ->and(byAgreementAnswers($scene, $card->id))->toBe(1)
        ->and(CompanyContext::run($scene->company->id, fn () => DB::table('action_invocations')->where('command_type', AnswerCardByAgreement::class)->count()))->toBe(1)
        ->and(byAgreementArrived($model))->toHaveCount(1)
        ->and(TradesmanTurns::outbound($scene->company))->toBe(1)
        ->and(byAgreementNextTurn($scene))->toBe(0);
});

it('karta, která s termínem nesouvisí, se dohodou o termínech schválit nedá (review #1858 S1)', function (string $type, array $payload) {
    ChainStepCommand::register();
    $scene = byAgreementScene();
    $card = Proposals::id(Proposals::raise($scene->company, $type, $payload, $scene->workerId, subjectType: 'conversation'));
    Turns::drainEvents();

    $result = CompanyActions::run($scene->company, new AnswerCardByAgreement($card), actor: Actor::assistantFor($scene->company->id, $scene->workerId));

    expect($result->rejectionCode(''))->toBe(AnswerCardByAgreement::NOT_GRANTED)
        ->and(Proposals::load($scene->company, $card)->status)->toBe(ProposalStatus::Pending);
})->with([
    'otázka' => ['question', ['kind' => 'text', 'text' => 'Co s tím čtvrtečním termínem?', 'options' => ['Ano, zrušit', 'Ne']]],
    'schválení zprávy' => ['approval', ['text' => 'Poslat Novákovi odpověď?', 'command' => ['type' => 'test_command', 'input' => []]]],
    'řetěz bez kroku termínu' => ['approval', ['text' => 'Poslat Novákovi odpověď?', 'command' => ['type' => 'chain', 'input' => ['steps' => [
        ['type' => ChainStepCommand::NAME, 'input' => []], ['type' => ChainStepCommand::NAME, 'input' => []],
    ]]]]],
]);

it('dohoda zapíše jen souhlas: k podržení času vede jen možnost, která souhlas není, a karta čeká (review #1858 kolo 2 L1)', function () {
    byAgreementTestModules();
    $scene = byAgreementScene();
    $card = Proposals::id(Proposals::raise($scene->company, 'question', ['kind' => 'test_other_time', 'text' => 'Nabídnout jiný čas?', 'job_id' => $scene->jobId, 'worker_user_id' => $scene->workerId], $scene->workerId, subjectType: 'conversation'));
    Turns::drainEvents();

    $result = CompanyActions::run($scene->company, new AnswerCardByAgreement($card), actor: Actor::assistantFor($scene->company->id, $scene->workerId));

    expect($result->rejectionCode(''))->toBe(AnswerCardByAgreement::NOT_GRANTED)
        ->and(Proposals::load($scene->company, $card)->status)->toBe(ProposalStatus::Pending);
});

it('akce, která zákazníka nedeklaruje ani není výslovně bez něj, povolení dohody nedostane (review #1858 kolo 2 L2)', function () {
    byAgreementTestModules();
    $scene = byAgreementScene();
    $card = Proposals::id(Proposals::raise($scene->company, 'approval', ['text' => 'Udělat to?', 'command' => ['type' => 'test_granted_by_agreement', 'input' => []]], $scene->workerId, subjectType: 'conversation'));
    Turns::drainEvents();

    $result = CompanyActions::run($scene->company, new AnswerCardByAgreement($card), actor: Actor::assistantFor($scene->company->id, $scene->workerId));

    expect($result->rejectionCode(''))->toBe(AnswerCardByAgreement::NOT_GRANTED)
        ->and(Proposals::load($scene->company, $card)->status)->toBe(ProposalStatus::Pending);
});

it('odpověď zapsaná dohodou není jeho výrok, i když kartu vyřídila za něj (#1613 část C)', function (bool $byAgreement, ?string $said, string $via) {
    $scene = byAgreementScene();
    $card = Proposals::id(Proposals::raise($scene->company, 'question', ['kind' => 'text', 'text' => 'Co s tím čtvrtečním termínem?', 'options' => ['Ano, zrušit', 'Ne']], $scene->workerId, subjectType: 'conversation'));
    Turns::drainEvents();
    Appointments::ok(Proposals::answer($scene->company, $scene->workerId, $card, ['option' => 'Ano, zrušit']));
    Turns::drainEvents();
    // Dohoda kartu otázky schválit nesmí (test výše); podmínku výroku proto zkouší uložená odpověď se znakem dohody.
    if ($byAgreement) {
        $stored = Proposals::load($scene->company, $card)->answer;
        DB::connection(Connections::OWNER)->table('proposals')->where('id', $card)->update(['answer' => json_encode([...$stored, 'by_agreement' => true], JSON_THROW_ON_ERROR)]);
    }
    [$answer, $outcome] = UserContext::run($scene->workerId, fn () => CompanyContext::run($scene->company->id, function () use ($card): array {
        $entry = ConversationEntry::query()->where('proposal_id', $card)->where('kind', 'proposal_outcome')->sole();

        return [app(CardAnswers::class)->answers([$entry])[$entry->id], app(CardAnswers::class)->systemOutcomes([$entry])[$entry->id]];
    }));

    expect($answer['said_on_card'])->toBe($said)
        ->and($outcome['answered_via'])->toBe($via);
})->with([
    'odpověď dohodou' => [true, null, 'agreement'],
    'jeho ťuknutí (kontrola, že test umí selhat)' => [false, 'Ano, zrušit', 'card'],
]);

/** Kolikrát byla karta `$card` zodpovězena. */
function byAgreementAnswers(Appointments $scene, string $card): int
{
    return CompanyContext::run($scene->company->id, fn () => DB::table('domain_events')->where('aggregate_id', $card)->where('type', 'proposal.answered')->count());
}

/**
 * Moduly jen pro testy kola 2 (review #1858): příkaz `test_granted_by_agreement` hlásící se k dohodě (se zakázkou
 * v obsahu podrží čas jako nabídka, bez ní vydá akci v oblasti termínů, která zákazníka nedeklaruje) a obsah otázky
 * `test_other_time`, jehož jediná možnost „jiný čas“ k tomu příkazu vede, ale souhlas není.
 */
function byAgreementTestModules(): void
{
    $command = new class implements GrantedByAgreement
    {
        public function name(): string
        {
            return 'test_granted_by_agreement';
        }

        public function validate(array $input, SubjectRef $subject): void {}

        public function requiresSignature(): bool
        {
            return false;
        }

        public function actor(ApprovedCommand $command): Actor
        {
            return Actor::tradesman($command->companyId, $command->approvedBy);
        }

        public function execute(Actor $actor, ApprovedCommand $command): Result
        {
            return new Result(Outcome::Ok, null);
        }

        public function grantedActions(array $input): array
        {
            return [isset($input['job_id'], $input['worker_user_id'])
                ? new HoldAppointment($input['job_id'], $input['worker_user_id'], AppointmentKind::Survey, [Appointments::slot('2026-11-11 09:00')], clearOfPending: true)
                : new class implements Action, InAppointmentsArea, RequestUntilGranted
                {
                    public function handle(ActionContext $context): array
                    {
                        return [];
                    }
                }];
        }
    };
    $content = new readonly class extends QuestionContentModule
    {
        public function name(): string
        {
            return 'test_other_time';
        }

        public function validate(array $payload, string $code): void {}

        protected function shape(): array
        {
            return PayloadSchema::object(['kind' => PayloadSchema::names($this->name()), 'text' => PayloadSchema::TEXT, 'job_id' => PayloadSchema::ID, 'worker_user_id' => PayloadSchema::ID]);
        }

        public function options(array $payload): array
        {
            return ['jiný čas'];
        }

        public function command(array $payload, array $answer): CommandCall
        {
            return new CommandCall('test_granted_by_agreement', ['job_id' => $payload['job_id'], 'worker_user_id' => $payload['worker_user_id']]);
        }
    };
    app()->instance('test.granted_by_agreement', $command);
    app()->instance('test.other_time', $content);
    app()->tag(['test.granted_by_agreement'], ProposalsServiceProvider::COMMANDS);
    app()->tag(['test.other_time'], ProposalsServiceProvider::QUESTION_CONTENTS);
    foreach ([DeferredCommands::class, QuestionContents::class, ProposalTypes::class] as $registry) {
        app()->forgetInstance($registry);
    }
}
