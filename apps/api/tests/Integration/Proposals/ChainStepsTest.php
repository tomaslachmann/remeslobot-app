<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\Result;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\Chain\ChainCommand;
use App\Domain\Proposals\Commands\ChainableCommand;
use App\Domain\Proposals\Commands\ComposesText;
use App\Domain\Proposals\Commands\DeferredCommand;
use App\Domain\Proposals\Commands\DeferredCommands;
use App\Domain\Proposals\Commands\LabelsKind;
use App\Domain\Proposals\ProposalsServiceProvider;
use App\Domain\Proposals\Subjects\SubjectRef;
use Illuminate\Support\Facades\Queue;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Proposals;
use Tests\Support\Proposals\ChainStepCommand;

/*
 * Co řetěz schválení přijme za kroky příkazu (#352, D7; review #1319 S1 a L2): jen přesně dva odložené příkazy,
 * které se do řetězu samy hlásí (`ChainableCommand`) a nemají schopnost, kterou by v řetězu ztratily (složený text,
 * „Ráno v …“, fakta selhání…), bez podpisu a se vstupem, který jejich modul přijme (fail-closed). Jinak návrh
 * nevznikne a model dostane `invalid_payload` s důvodem.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Proposals::registerTestModules();
    ChainStepCommand::register();
    Queue::fake();
});

/** Výsledek založení schválení s řetězem se vstupem `$input`. */
function raiseChain(array $input): Result
{
    [$a] = Companies::two();

    return Proposals::raise($a, 'approval', ['text' => 'Provést?', 'command' => ['type' => ChainCommand::NAME, 'input' => $input]], Proposals::room($a));
}

/** Krok testovacího příkazu, který řetěz přijme. */
function okStep(): array
{
    return ['type' => ChainStepCommand::NAME, 'input' => []];
}

it('řetěz, který nejde provést po krocích, návrh nezaloží a řekne proč', function (array $input, string $reason) {
    $result = raiseChain($input);

    expect($result->outcome)->toBe(Outcome::Rejected)
        ->and($result->data['code'] ?? null)->toBe('invalid_payload')
        ->and($result->reason)->toContain($reason);
})->with([
    'jeden krok' => [['steps' => [okStep()]], 'Řetěz má právě 2 kroky.'],
    'tři kroky' => [['steps' => [okStep(), okStep(), okStep()]], 'Řetěz má právě 2 kroky.'],
    'kroky jako objekt' => [['steps' => ['a' => okStep(), 'b' => okStep()]], 'Řetěz má právě 2 kroky.'],
    'pole navíc vedle kroků' => [['steps' => [okStep(), okStep()], 'navic' => true], 'Navíc [navic]'],
    'řetěz v řetězu' => [['steps' => [okStep(), ['type' => ChainCommand::NAME, 'input' => ['steps' => [okStep(), okStep()]]]]], 'Příkaz chain krokem řetězu být nemůže.'],
    'příkaz s popisem druhu, který se do řetězu nehlásí' => [['steps' => [okStep(), ['type' => 'test_command', 'input' => []]]], 'Příkaz test_command krokem řetězu být nemůže.'],
    'příkaz, který se do řetězu nehlásí' => [['steps' => [okStep(), ['type' => 'test_rename_user', 'input' => ['name' => 'Jan']]]], 'Příkaz test_rename_user krokem řetězu být nemůže.'],
    // Příkazy termínu, které řešení srážky nepoužívá, se do řetězu nehlásí (review #1322 kolo 2, L1).
    'odmítnutí termínu' => [['steps' => [okStep(), ['type' => 'decline_appointment', 'input' => []]]], 'Příkaz decline_appointment krokem řetězu být nemůže.'],
    'prodloužení podržení' => [['steps' => [okStep(), ['type' => 'extend_appointment_hold', 'input' => []]]], 'Příkaz extend_appointment_hold krokem řetězu být nemůže.'],
    'neznámý příkaz' => [['steps' => [okStep(), ['type' => 'neexistuje', 'input' => []]]], 'Odložený příkaz neexistuje neexistuje.'],
    'příkaz s podpisem, který se do řetězu nehlásí' => [['steps' => [okStep(), ['type' => 'test_money', 'input' => []]]], 'Příkaz test_money krokem řetězu být nemůže.'],
    'neplatný vstup kroku' => [['steps' => [okStep(), ['type' => ChainStepCommand::NAME, 'input' => ['navic' => true]]]], 'Testovací příkaz bere jen fail, no_reason, throw_once, lookup_missing a missing_aggregate.'],
    'pole navíc v kroku' => [['steps' => [okStep(), [...okStep(), 'navic' => true]]], 'Navíc [navic]'],
    'krok bez vstupu' => [['steps' => [okStep(), ['type' => ChainStepCommand::NAME]]], 'chybí [input]'],
]);

/** Zaregistruje testovací příkaz pod jménem `$name` (krok, který testovací moduly nemají). */
function bindChainStep(DeferredCommand $command): void
{
    app()->bind("test.{$command->name()}", fn () => $command);
    app()->tag(["test.{$command->name()}"], ProposalsServiceProvider::COMMANDS);
    app()->forgetInstance(DeferredCommands::class);
}

/** Krok, který se do řetězu hlásí; `$signed` = vyžaduje podpis zařízení. */
abstract class ChainStepProbe implements ChainableCommand
{
    public function __construct(private string $name, private bool $signed = false) {}

    public function name(): string
    {
        return $this->name;
    }

    public function validate(array $input, SubjectRef $subject): void {}

    public function requiresSignature(): bool
    {
        return $this->signed;
    }

    public function actor(ApprovedCommand $command): Actor
    {
        return Actor::system($command->companyId);
    }

    public function execute(Actor $actor, ApprovedCommand $command): Result
    {
        return new Result(Outcome::Ok, null);
    }
}

it('krok, který se do řetězu hlásí, se odmítne s podpisem i se schopností, kterou řetěz nepodporuje', function (ChainableCommand $step, string $reason) {
    bindChainStep($step);

    $result = raiseChain(['steps' => [okStep(), ['type' => $step->name(), 'input' => []]]]);

    expect($result->outcome)->toBe(Outcome::Rejected)
        ->and($result->data['code'] ?? null)->toBe('invalid_payload')
        ->and($result->reason)->toBe($reason);
})->with([
    's podpisem' => [fn () => new class('test_signed_step', signed: true) extends ChainStepProbe {}, 'Příkaz test_signed_step se potvrzuje zvlášť, krokem řetězu být nemůže.'],
    'se složeným textem' => [fn () => new class('test_composed_step') extends ChainStepProbe implements ComposesText
    {
        public function text(array $input): ?string
        {
            return 'Složená věta.';
        }
    }, 'Příkaz test_composed_step krokem řetězu být nemůže.'],
    's popisem druhu, který řetěz nenese' => [fn () => new class('test_labelled_step') extends ChainStepProbe implements LabelsKind
    {
        public function kindLabel(): string
        {
            return 'testovací krok';
        }
    }, 'Příkaz test_labelled_step krokem řetězu být nemůže.'],
]);

it('příkaz bez jiné schopnosti, který se do řetězu nehlásí, se odmítne', function () {
    // Jen Named a DeferredCommand: odmítne ho jedině chybějící přihláška (ChainableCommand), ne seznam schopností.
    bindChainStep(new class implements DeferredCommand
    {
        public function name(): string
        {
            return 'test_unlisted_step';
        }

        public function validate(array $input, SubjectRef $subject): void {}

        public function requiresSignature(): bool
        {
            return false;
        }

        public function actor(ApprovedCommand $command): Actor
        {
            return Actor::system($command->companyId);
        }

        public function execute(Actor $actor, ApprovedCommand $command): Result
        {
            return new Result(Outcome::Ok, null);
        }
    });

    $result = raiseChain(['steps' => [okStep(), ['type' => 'test_unlisted_step', 'input' => []]]]);

    expect($result->outcome)->toBe(Outcome::Rejected)
        ->and($result->data['code'] ?? null)->toBe('invalid_payload')
        ->and($result->reason)->toBe('Příkaz test_unlisted_step krokem řetězu být nemůže.');
});

it('krok, který se do řetězu hlásí a nic navíc nemá, řetěz přijme', function () {
    bindChainStep(new class('test_plain_step') extends ChainStepProbe {});

    expect(raiseChain(['steps' => [okStep(), ['type' => 'test_plain_step', 'input' => []]]])->outcome)->toBe(Outcome::Ok);
});
