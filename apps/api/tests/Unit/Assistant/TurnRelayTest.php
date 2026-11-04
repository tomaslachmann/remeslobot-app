<?php

use App\Domain\Ai\StopReason;
use App\Domain\Ai\Stream\Done;
use App\Domain\Ai\Stream\TextDelta;
use App\Domain\Assistant\Modes\Tradesman\TurnRelay;
use App\Domain\Conversation\Stream\ConversationStream;

/*
 * Stream nesmí brzdit tah (#219, review L5): pomalé předání relé umlčí do konce volání modelu,
 * takže tah ztratí nejvýš jedno čekání na gateway.
 */

/** Gateway, která zprávu převezme, ale každé předání trvá `$delayMs`. */
function slowStream(int $delayMs): ConversationStream
{
    return new class($delayMs) implements ConversationStream
    {
        public int $published = 0;

        public function __construct(private readonly int $delayMs) {}

        public function publish(string $companyId, string $userId, array $message): bool
        {
            $this->published++;
            usleep($this->delayMs * 1000);

            return true;
        }
    };
}

it('pomalé předání relé umlčí do konce volání; rychlé pokračuje', function (int $delayMs, int $expected) {
    $stream = slowStream($delayMs);
    $relay = new TurnRelay($stream, 'firma', 'uzivatel', 'tah-1');

    $relay(new TextDelta('Zítra '));
    usleep((TurnRelay::INTERVAL_MS + 10) * 1000);
    $relay(new TextDelta('máš volno.'));
    $relay(new Done(StopReason::EndTurn));

    expect($stream->published)->toBe($expected);
})->with([
    'pomalá gateway' => [TurnRelay::SLOW_MS + 30, 1],
    'rychlá gateway' => [0, 3],
]);
