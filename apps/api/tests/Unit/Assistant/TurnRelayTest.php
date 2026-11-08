<?php

use App\Domain\Ai\StopReason;
use App\Domain\Ai\Stream\Done;
use App\Domain\Ai\Stream\Event;
use App\Domain\Ai\Stream\Failed;
use App\Domain\Ai\Stream\FailureCategory;
use App\Domain\Ai\Stream\TextDelta;
use App\Domain\Ai\Stream\ToolCallEnd;
use App\Domain\Ai\Stream\ToolCallStart;
use App\Domain\Assistant\Modes\Tradesman\TurnRelay;
use App\Domain\Conversation\Stream\ConversationStream;

/*
 * Relé drží text volání modelu, dokud se neví, co je zač (#705, rozhodnutí zakladatele „Podržet
 * text“): po začátku volání nástroje jde jako přemýšlení, po konci volání jako odpověď. Přemýšlení
 * a odpověď se nesmí plést a tah bez nástroje žádné přemýšlení nemá.
 */

/** Gateway, která si pamatuje předané události. */
function recordingRelayStream(bool $accepts = true): ConversationStream
{
    return new class($accepts) implements ConversationStream
    {
        /** @var list<array<string, string|int>> události v pořadí předání */
        public array $events = [];

        public function __construct(private readonly bool $accepts) {}

        public function publish(string $companyId, string $userId, array $message): bool
        {
            $this->events[] = $message['event'];

            return $this->accepts;
        }
    };
}

function relayFor(ConversationStream $stream): TurnRelay
{
    return new TurnRelay($stream, 'firma', 'uzivatel', 'tah-1');
}

it('text před voláním nástroje drží a po začátku nástroje pošle celý jako přemýšlení', function () {
    $stream = recordingRelayStream();
    $relay = relayFor($stream);

    $relay(new TextDelta('Mrknu '));
    $relay(new TextDelta('do kalendáře.'));
    expect($stream->events)->toBe([]);

    $relay(new ToolCallStart('call_1', 1, 'free_time'));
    $relay(new ToolCallEnd(1));
    $relay(new Done(StopReason::ToolCall));

    expect($stream->events)->toBe([
        ['type' => 'thinking_delta', 'text' => 'Mrknu do kalendáře.'],
        ['type' => 'done', 'stop_reason' => 'tool_call'],
    ]);
});

it('tah bez nástroje přemýšlení nepošle: celý text je odpověď', function (Event $end, array $expected) {
    $stream = recordingRelayStream();
    $relay = relayFor($stream);

    $relay(new TextDelta('Zítra '));
    $relay(new TextDelta('máš volno.'));
    expect($stream->events)->toBe([]);

    $relay($end);

    expect($stream->events)->toBe([['type' => 'text_delta', 'text' => 'Zítra máš volno.'], $expected]);
})->with([
    'done' => [fn () => new Done(StopReason::EndTurn), ['type' => 'done', 'stop_reason' => 'end_turn']],
    'error' => [fn () => new Failed(FailureCategory::Provider), fn () => (new Failed(FailureCategory::Provider))->payload()],
]);

it('souběžná volání nástrojů pošlou přemýšlení jednou; volání bez textu ho nepošle', function () {
    $withText = recordingRelayStream();
    $relay = relayFor($withText);
    $relay(new TextDelta('Mrknu na to.'));
    $relay(new ToolCallStart('call_1', 1, 'free_time'));
    $relay(new ToolCallStart('call_2', 2, 'visits'));
    $relay(new Done(StopReason::ToolCall));

    $withoutText = recordingRelayStream();
    $silent = relayFor($withoutText);
    $silent(new ToolCallStart('call_1', 0, 'free_time'));
    $silent(new Done(StopReason::ToolCall));

    expect(array_column($withText->events, 'type'))->toBe(['thinking_delta', 'done'])
        ->and(array_column($withoutText->events, 'type'))->toBe(['done']);
});

it('gateway zprávu nepřevezme: konec volání stejně zkusí poslat', function () {
    $stream = recordingRelayStream(accepts: false);
    $relay = relayFor($stream);

    $relay(new TextDelta('Mrknu na to.'));
    $relay(new ToolCallStart('call_1', 1, 'free_time'));
    $relay(new Done(StopReason::ToolCall));

    expect(array_column($stream->events, 'type'))->toBe(['thinking_delta', 'done']);
});
