<?php

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\Result;
use App\Domain\Actions\Risk\RequestUntilGranted\RequestUntilGranted;
use App\Domain\Appointments\Actions\HoldAppointment;
use App\Domain\Calendar\AppointmentKind;
use App\Domain\Proposals\Actions\AnswerCardByAgreement;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\ChainableCommand;
use App\Domain\Proposals\Commands\DeferredCommands;
use App\Domain\Proposals\Commands\GrantedByAgreement;
use App\Domain\Proposals\ProposalsServiceProvider;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\CommandCall;
use App\Domain\Proposals\Types\PayloadSchema;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Proposals\Types\Question\QuestionContentModule;
use App\Domain\Proposals\Types\Question\QuestionContents;
use App\Domain\Rooms\Outbound\TemplateAreas\Appointments\InAppointmentsArea;
use App\Domain\Rules\Defaults\DefaultAgreements;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Proposals;
use Tests\Support\Proposals\ChainStepCommand;

/*
 * Pojistky odpovědi dohodou (`AnswerCardByAgreement`, #1613 část C, story #1819, review #1858): kterou kartu a jakou
 * odpovědí smí dohoda o termínech vyřídit místo řemeslníka. Akce se spouští přímo, bez tahu; firma má výchozí dohody
 * nové firmy. Cestu přes tah řemeslníka testuje `AppointmentCardByAgreementTest`. „Teď“ je pondělí 9. 11. 2026 10:00.
 *
 * | situace | výsledek |
 * |---|---|
 * | karta, která s termínem nesouvisí (otázka, schválení zprávy, řetěz bez kroku termínu) | `not_granted`, karta čeká |
 * | k úkonu termínu vede jen možnost, která souhlas není; akce bez deklarace zákazníka | `not_granted`, karta čeká |
 * | řetěz s víc akcemi, dohoda povolí jen jednu / obě | `not_granted` / karta projde |
 * | karta s podpisem | `signature_required`, karta čeká |
 * | akci spustí parťák, který za uživatele nejedná | `answer_by_tradesman`, karta čeká |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Proposals::registerTestModules();
    Queue::fake();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
});

it('karta, která s termínem nesouvisí, se dohodou o termínech schválit nedá (review #1858 S1)', function (string $type, array $payload) {
    ChainStepCommand::register();
    $scene = agreementGuardScene();
    $card = Proposals::id(Proposals::raise($scene->company, $type, $payload, $scene->workerId, subjectType: 'conversation'));
    Turns::drainEvents();

    $result = agreementGuardAnswer($scene, $card);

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
    agreementGuardModules();
    $scene = agreementGuardScene();
    $card = Proposals::id(Proposals::raise($scene->company, 'question', ['kind' => 'test_other_time', 'text' => 'Nabídnout jiný čas?', 'job_id' => $scene->jobId, 'worker_user_id' => $scene->workerId], $scene->workerId, subjectType: 'conversation'));
    Turns::drainEvents();

    $result = agreementGuardAnswer($scene, $card);

    expect($result->rejectionCode(''))->toBe(AnswerCardByAgreement::NOT_GRANTED)
        ->and(Proposals::load($scene->company, $card)->status)->toBe(ProposalStatus::Pending);
});

it('akce, která zákazníka nedeklaruje ani není výslovně bez něj, povolení dohody nedostane (review #1858 kolo 2 L2)', function () {
    agreementGuardModules();
    $scene = agreementGuardScene();
    $card = Proposals::id(Proposals::raise($scene->company, 'approval', ['text' => 'Udělat to?', 'command' => ['type' => 'test_granted_by_agreement', 'input' => []]], $scene->workerId, subjectType: 'conversation'));
    Turns::drainEvents();

    $result = agreementGuardAnswer($scene, $card);

    expect($result->rejectionCode(''))->toBe(AnswerCardByAgreement::NOT_GRANTED)
        ->and(Proposals::load($scene->company, $card)->status)->toBe(ProposalStatus::Pending);
});

it('řetěz s víc akcemi pod dohodou: dohoda musí povolit každou, jinak karta čeká; obě povolené kartu pustí (#1819 mutace)', function (bool $secondGranted, ProposalStatus $status) {
    agreementGuardModules();
    $scene = agreementGuardScene();
    $hold = ['job_id' => $scene->jobId, 'worker_user_id' => $scene->workerId];
    $card = agreementGuardCard($scene, ['type' => 'chain', 'input' => ['steps' => [
        ['type' => 'test_granted_by_agreement', 'input' => $hold], ['type' => 'test_granted_by_agreement', 'input' => $secondGranted ? $hold : []],
    ]]]);

    $result = agreementGuardAnswer($scene, $card);

    expect($result->rejectionCode(''))->toBe($secondGranted ? '' : AnswerCardByAgreement::NOT_GRANTED)
        ->and(Proposals::load($scene->company, $card)->status)->toBe($status);
})->with([
    'druhý krok bez povolení' => [false, ProposalStatus::Pending],
    'oba kroky povolené (kontrola)' => [true, ProposalStatus::Answered],
]);

it('karta s podpisem: dohoda ji neodpoví, ani když úkon povoluje, karta čeká (#1819 mutace)', function () {
    agreementGuardModules();
    $scene = agreementGuardScene();
    $card = agreementGuardCard($scene, ['type' => 'test_granted_by_agreement', 'input' => ['job_id' => $scene->jobId, 'worker_user_id' => $scene->workerId]], signed: true);

    $result = agreementGuardAnswer($scene, $card);

    expect($result->rejectionCode(''))->toBe('signature_required')
        ->and(Proposals::load($scene->company, $card)->status)->toBe(ProposalStatus::Pending);
});

it('dohodou odpovídá jen parťák, který jedná za uživatele: parťák bez uživatele (strana zákazníka) kartu neodpoví, i když brána úkon povolí (#1819 mutace)', function () {
    agreementGuardModules();
    $scene = agreementGuardScene();
    $card = agreementGuardCard($scene, ['type' => 'test_granted_by_agreement', 'input' => ['job_id' => $scene->jobId, 'worker_user_id' => $scene->workerId]]);

    $result = agreementGuardAnswer($scene, $card, Actor::assistant($scene->company->id));

    expect($result->rejectionCode(''))->toBe('answer_by_tradesman')
        ->and(Proposals::load($scene->company, $card)->status)->toBe(ProposalStatus::Pending);
});

/** Scéna s výchozími dohodami nové firmy (dohoda o termínech „proveď a oznam“ pro celou firmu). */
function agreementGuardScene(): Appointments
{
    $scene = Appointments::scene();
    foreach (app(DefaultAgreements::class)->forNewCompany() as $agreement) {
        Appointments::ok(CompanyActions::run($scene->company, $agreement, actor: $scene->tradesman()));
    }
    Turns::drainEvents();

    return $scene;
}

/**
 * Karta schválení s příkazem `$command` v jeho rozhovoru; `$signed` = souhlas musí podepsat zařízení.
 *
 * @param  array<string, mixed>  $command
 */
function agreementGuardCard(Appointments $scene, array $command, bool $signed = false): string
{
    $card = Proposals::id(Proposals::raise($scene->company, 'approval', ['text' => 'Udělat to?', 'command' => $command], $scene->workerId, requiresSignature: $signed, subjectType: 'conversation'));
    Turns::drainEvents();

    return $card;
}

/** Odpověď dohodou na kartu `$card`, jak ji spustí parťák za řemeslníka (nebo `$actor`). */
function agreementGuardAnswer(Appointments $scene, string $card, ?Actor $actor = null): Result
{
    return CompanyActions::run($scene->company, new AnswerCardByAgreement($card), actor: $actor ?? Actor::assistantFor($scene->company->id, $scene->workerId));
}

/**
 * Moduly jen pro tyto testy (review #1858): příkaz `test_granted_by_agreement` hlásící se k dohodě i jako krok řetězu
 * (se zakázkou ve vstupu podrží čas jako nabídka, bez ní vydá akci v oblasti termínů, která zákazníka nedeklaruje) a obsah otázky
 * `test_other_time`, jehož jediná možnost „jiný čas“ k tomu příkazu vede, ale souhlas není.
 */
function agreementGuardModules(): void
{
    $command = new class implements ChainableCommand, GrantedByAgreement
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
