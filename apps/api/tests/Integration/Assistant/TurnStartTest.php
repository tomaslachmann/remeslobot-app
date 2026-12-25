<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\AssistantTurns;
use App\Domain\Assistant\Internal\TurnFollowUps;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Internal\TurnState;
use App\Domain\Assistant\Modes\TurnMode;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Assistant\RecoverAssistantTurn;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Starts\Message\MessageStart;
use App\Domain\Assistant\Starts\TurnStart;
use App\Domain\Assistant\Starts\TurnStarts;
use App\Domain\Assistant\Subjects\TurnSubject;
use App\Support\Queue\QueueWorkers;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Rooms;

/*
 * Šev startu tahu (#1093, část A): režim říká, ze kterého startu tah začíná a ve které frontě běží
 * jeho joby; `AssistantTurns` se podle režimu nevětví. Chování běžného tahu se nemění.
 * Část B1: tah z podnětů (`event`) nemá `last_input_id`, každý jiný ho mít musí.
 */

uses(CleanDatabase::class);

beforeEach(fn () => Turns::registerTestModules());

it('každý režim začíná startem z registru a jeho fronta má worker', function () {
    $starts = app(TurnStarts::class);
    $queues = app(QueueWorkers::class)->queues();

    foreach (app(TurnModes::class)->all() as $mode) {
        expect($starts->of($mode)->name())->toBe($mode->startsFrom())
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

        public function took(AssistantTurn $turn): bool
        {
            return $this->messages->took($turn);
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

it('tah z podnětů jde založit bez vstupu ze zpráv, jiný tah bez něj ani tah z podnětů s ním ne', function () {
    $a = Companies::create('Hájek instalatérství');
    $journal = app(TurnJournal::class);
    $start = fn (string $trigger, ?string $lastInputId) => $journal->start($a->id, AssistantMode::Watcher, 'room', (string) Str::uuid7(), null, $lastInputId, 'test-1', $trigger);

    $cues = $start('event', null);

    expect($cues?->lastInputId)->toBeNull()
        ->and($cues?->trigger)->toBe('event')
        ->and(fn () => $start('message', null))->toThrow(QueryException::class, 'assistant_turns_last_input_check')
        ->and(fn () => $start('event', (string) Str::uuid7()))->toThrow(QueryException::class, 'assistant_turns_last_input_check');
});

it('vstup ze zpráv přečte jen tah, který ho má; u tahu z podnětů je to chyba programu', function () {
    $a = Companies::create('Hájek instalatérství');
    $message = app(TurnJournal::class)->start($a->id, AssistantMode::Customer, 'room', (string) Str::uuid7(), null, $last = (string) Str::uuid7(), 'test-1');
    $cues = app(TurnJournal::class)->start($a->id, AssistantMode::Watcher, 'room', (string) Str::uuid7(), null, null, 'test-1', 'event');

    expect($message?->lastInput())->toBe($last)
        ->and(fn () => $cues?->lastInput())->toThrow(LogicException::class, 'nebere vstupy ze zpráv');
});

it('skončený tah z podnětů kurzor zpráv nevrátí na začátek: nezodpovězené jsou dál jen zprávy po posledním tahu ze zpráv', function () {
    $a = Companies::create('Hájek instalatérství');
    $first = Rooms::sms($a, '+420777123456', 'Kape mi baterie.');
    $room = (string) $first->roomId;
    $journal = app(TurnJournal::class);
    $answered = $journal->start($a->id, AssistantMode::Customer, 'room', $room, null, (string) $first->messageId, 'test-1');
    $journal->finish($answered ?? throw new LogicException('Tah nevznikl.'), TurnState::Done);
    $second = Rooms::sms($a, '+420777123456', 'A ještě kohoutek.');
    $cues = $journal->start($a->id, AssistantMode::Customer, 'room', $room, null, null, 'test-1', 'event');
    $journal->finish($cues ?? throw new LogicException('Tah nevznikl.'), TurnState::Done);

    expect(app(AssistantTurns::class)->unansweredRange($a->id, 'room', $room, AssistantMode::Customer))
        ->toBe(['after_input_id' => $first->messageId, 'last_input_id' => $second->messageId]);
});

it('selhaný tah ze zpráv ani navazující tah další job nezdrží: čekající zprávy začnou řetěz od kola 0', function (string $trigger) {
    Queue::fake();
    $a = Companies::create('Hájek instalatérství');
    $first = Rooms::sms($a, '+420777123456', 'Kape mi baterie.');
    $room = (string) $first->roomId;
    $journal = app(TurnJournal::class);
    $turn = $journal->start($a->id, AssistantMode::Customer, 'room', $room, null, $first->messageId, 'test-1', $trigger) ?? throw new LogicException('tah nevznikl');
    $journal->finish($turn, TurnState::Failed, 'retries_exhausted');
    Rooms::sms($a, '+420777123456', 'A ještě ten kohoutek.');

    (new RecoverAssistantTurn($a->id, 'room', $room, AssistantMode::Customer, round: 2))->next();

    Queue::assertPushed(RunAssistantTurn::class, fn (RunAssistantTurn $job) => [$job->round, $job->delay] === [0, 0]);
})->with([TurnJournal::MESSAGE, TurnFollowUps::TRIGGER]);
