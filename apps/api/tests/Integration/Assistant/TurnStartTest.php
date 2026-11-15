<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Modes\TurnMode;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Assistant\RecoverAssistantTurn;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Starts\Message\MessageStart;
use App\Domain\Assistant\Starts\TurnStart;
use App\Domain\Assistant\Starts\TurnStarts;
use App\Domain\Assistant\Subjects\TurnSubject;
use App\Support\Queue\QueueWorkers;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Rooms;

/*
 * Šev startu tahu (#1093, část A): režim říká, ze kterého startu tah začíná a ve které frontě běží
 * jeho joby; `AssistantTurns` se podle režimu nevětví. Chování běžného tahu se nemění.
 */

uses(CleanDatabase::class);

beforeEach(fn () => Turns::registerTestModules());

it('každý režim začíná startem z registru a jeho fronta má worker', function () {
    $starts = app(TurnStarts::class);
    $queues = app(QueueWorkers::class)->queues();

    foreach (app(TurnModes::class)->all() as $mode) {
        expect($starts->of($mode))->toBeInstanceOf(TurnStart::class)
            ->and($queues)->toContain($mode->queue());
    }
});

it('joby tahu watcher jdou do fronty watcher, ostatní režimy zůstávají ve frontě assistant', function () {
    $expected = [];
    $queues = [];

    foreach (app(TurnModes::class)->all() as $mode) {
        $expected[$mode->name()] = $mode->mode() === AssistantMode::Watcher ? 'watcher' : 'assistant';
        $queues[$mode->name()] = [
            (new RunAssistantTurn('company', 'room', 'subject', $mode->mode()))->queue,
            (new RecoverAssistantTurn('company', 'room', 'subject', $mode->mode()))->queue,
        ];
    }

    expect($queues)->toBe(array_map(fn (string $queue) => [$queue, $queue], $expected))
        ->and(array_keys($queues))->toContain(AssistantMode::Customer->value, AssistantMode::Tradesman->value, AssistantMode::Dictation->value, AssistantMode::DrawerSearch->value, AssistantMode::Watcher->value);
});

it('start, který vstupy tahu nezabere, ukončí tah bez volání modelu', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = (string) Rooms::sms($a, '+420777123456', 'Kape mi baterie.')->roomId;
    $messages = app(MessageStart::class);
    app()->instance(TurnStarts::class, new TurnStarts([new readonly class($messages) implements TurnStart
    {
        public function __construct(private MessageStart $messages) {}

        public function name(): string
        {
            return $this->messages->name();
        }

        public function open(string $companyId, TurnSubject $subject, string $subjectId, TurnMode $mode, ?string $untilInputId = null): ?AssistantTurn
        {
            return $this->messages->open($companyId, $subject, $subjectId, $mode, $untilInputId);
        }

        public function take(AssistantTurn $turn): bool
        {
            return false;
        }

        public function waiting(string $companyId, TurnSubject $subject, string $subjectId, TurnMode $mode): bool
        {
            return $this->messages->waiting($companyId, $subject, $subjectId, $mode);
        }

        public function range(string $companyId, TurnSubject $subject, string $subjectId, TurnMode $mode): array
        {
            return $this->messages->range($companyId, $subject, $subjectId, $mode);
        }
    }]));
    FakeModel::swap([]);

    $pending = Turns::run($a, $room);
    [$turn] = Turns::all($a);

    expect($pending)->toBeFalse()
        ->and($turn->state)->toBe('done')
        ->and($turn->error)->toBeNull()
        ->and($turn->model)->toBeNull()
        ->and(Turns::steps($a))->toBe([])
        ->and(Turns::handoffs($a))->toBe([]);
});
