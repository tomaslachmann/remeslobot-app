<?php

use App\Domain\Ai\StopReason;
use App\Domain\Ai\Stream\Done;
use App\Domain\Ai\Stream\Event;
use App\Domain\Ai\Stream\Failed;
use App\Domain\Ai\Stream\FailureCategory;
use App\Domain\Ai\Stream\TextDelta;
use App\Domain\Assistant\Modes\Tradesman\TurnRelay;
use App\Domain\Conversation\Stream\ConversationStream;

/*
 * Stream nesmí brzdit tah (#219, review L5): pomalé předání relé umlčí do konce volání modelu,
 * takže tah ztratí nejvýš jedno čekání na gateway a pak ještě jedno na konec volání. Konec
 * (`done`/`error`) jde i z umlčeného relé právě jednou (review 2. kola L2).
 */

/** Gateway, která zprávu převezme (`$accepts`), ale každé předání trvá `$delayMs`. */
function slowStream(int $delayMs, bool $accepts = true): ConversationStream
{
    return new class($delayMs, $accepts) implements ConversationStream
    {
        /** @var list<string> druhy událostí v pořadí předání */
        public array $events = [];

        public function __construct(private readonly int $delayMs, private readonly bool $accepts) {}

        public function publish(string $companyId, string $userId, array $message): bool
        {
            $this->events[] = $message['event']['type'];
            usleep($this->delayMs * 1000);

            return $this->accepts;
        }
    };
}

it('pomalé předání relé umlčí do konce volání, konec ale pošle; rychlé pokračuje', function (int $delayMs, array $expected) {
    $stream = slowStream($delayMs);
    $relay = new TurnRelay($stream, 'firma', 'uzivatel', 'tah-1');

    $relay(new TextDelta('Zítra '));
    usleep((TurnRelay::INTERVAL_MS + 10) * 1000);
    $relay(new TextDelta('máš volno.'));
    $relay(new Done(StopReason::EndTurn));

    expect($stream->events)->toBe($expected);
})->with([
    'pomalá gateway' => [TurnRelay::SLOW_MS + 30, ['text_delta', 'done']],
    'rychlá gateway' => [0, ['text_delta', 'text_delta', 'done']],
]);

it('gateway zprávu nepřevezme: umlčené relé zbytek textu nepošle, konec volání ale ano, právě jednou', function (Event $end, string $type) {
    $stream = slowStream(0, accepts: false);
    $relay = new TurnRelay($stream, 'firma', 'uzivatel', 'tah-1');

    $relay(new TextDelta('Zítra '));
    usleep((TurnRelay::INTERVAL_MS + 10) * 1000);
    $relay(new TextDelta('máš volno.'));
    $relay($end);

    expect($stream->events)->toBe(['text_delta', $type]);
})->with([
    'done' => [fn () => new Done(StopReason::EndTurn), 'done'],
    'error' => [fn () => new Failed(FailureCategory::Provider), 'error'],
]);
