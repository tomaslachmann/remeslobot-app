<?php

use App\Domain\Ai\StopReason;
use App\Domain\Ai\Stream\Done;
use App\Domain\Ai\Stream\Failed;
use App\Domain\Ai\Stream\FailureCategory;
use App\Domain\Ai\Stream\Restarted;
use App\Domain\Ai\Stream\TextDelta;
use App\Domain\Ai\Stream\ToolCallEnd;
use App\Domain\Ai\Stream\ToolCallStart;
use App\Domain\Assistant\Modes\Tradesman\TurnRelay;
use App\Domain\Conversation\Stream\ConversationStream;
use App\Domain\Conversation\Stream\TextRetracted;

/*
 * Relé drží text volání modelu, dokud se neví, co je zač (#705, rozhodnutí zakladatele „Podržet
 * text“): rozhoduje konec volání. `done` s voláním nástroje ho pošle jako přemýšlení, `done` s koncem tahu
 * jako odpověď a `error` i jiné `done` (useknutí, #1727) ho zahodí. Přemýšlení a odpověď se nesmí plést a tah bez nástroje žádné
 * přemýšlení nemá.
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

/** Relé zadržuje text volání `get_total`, jak mu to předá režim `tradesman` (#923). */
function relayFor(ConversationStream $stream, bool $withheld = false): TurnRelay
{
    return new TurnRelay($stream, 'firma', 'uzivatel', 'tah-1', $withheld, withholding: ['get_total']);
}

it('text volání drží až do konce a při volání nástroje ho pošle celý jako přemýšlení', function () {
    $stream = recordingRelayStream();
    $relay = relayFor($stream);

    $relay(new TextDelta('Mrknu '));
    $relay(new TextDelta('do kalendáře.'));
    $relay(new ToolCallStart('call_1', 1, 'get_free_time'));
    $relay(new ToolCallEnd(1));
    expect($stream->events)->toBe([]);

    $relay(new Done(StopReason::ToolCall));

    expect($stream->events)->toBe([
        ['type' => 'thinking_delta', 'text' => 'Mrknu do kalendáře.'],
        ['type' => 'done', 'stop_reason' => 'tool_call'],
    ]);
});

it('tah bez nástroje přemýšlení nepošle: celý text je odpověď', function () {
    $stream = recordingRelayStream();
    $relay = relayFor($stream);

    $relay(new TextDelta('Zítra '));
    $relay(new TextDelta('máš volno.'));
    expect($stream->events)->toBe([]);

    $relay(new Done(StopReason::EndTurn));

    expect($stream->events)->toBe([['type' => 'text_delta', 'text' => 'Zítra máš volno.'], ['type' => 'done', 'stop_reason' => 'end_turn']]);
});

it('selhání držený text zahodí a pošle jen error', function () {
    $stream = recordingRelayStream();
    $relay = relayFor($stream);
    $failed = new Failed(FailureCategory::Provider);

    $relay(new TextDelta('Zítra máš'));
    $relay($failed);

    expect($stream->events)->toBe([$failed->payload()]);
});

it('volání, které po přerušení začíná znovu, začne znovu i v relé: z přerušeného pokusu nezbude text ani zadržení (#83)', function () {
    $stream = recordingRelayStream();
    $relay = relayFor($stream);

    $relay(new TextDelta('Odhadem 8 000'));
    $relay(new ToolCallStart('call_1', 1, 'get_total'));
    $relay(new Restarted);
    $relay(new TextDelta('Zítra máš volno.'));
    $relay(new Done(StopReason::EndTurn));

    expect($stream->events)->toBe([['type' => 'text_delta', 'text' => 'Zítra máš volno.'], ['type' => 'done', 'stop_reason' => 'end_turn']]);
});

it('tah, který sečetl peníze, text nepustí ani po opakovaném volání (#83, #923)', function () {
    $stream = recordingRelayStream();
    $relay = relayFor($stream, withheld: true);

    $relay(new TextDelta('Dluží ti'));
    $relay(new Restarted);
    $relay(new TextDelta('Dluží ti 8 470 Kč.'));
    $relay(new Done(StopReason::EndTurn));

    expect($stream->events)->toBe([['type' => 'done', 'stop_reason' => 'end_turn']]);
});

it('bloky text, nástroj, text: všechen text volání s nástrojem je přemýšlení', function () {
    $stream = recordingRelayStream();
    $relay = relayFor($stream);

    $relay(new TextDelta('Mrknu na to. '));
    $relay(new ToolCallStart('call_1', 1, 'get_free_time'));
    $relay(new TextDelta('A ještě návštěvy.'));
    $relay(new ToolCallStart('call_2', 3, 'list_visits'));
    $relay(new Done(StopReason::ToolCall));

    expect($stream->events)->toBe([
        ['type' => 'thinking_delta', 'text' => 'Mrknu na to. A ještě návštěvy.'],
        ['type' => 'done', 'stop_reason' => 'tool_call'],
    ]);
});

it('text volání, které neskončilo řádně (useknutí limitem délky), v aplikaci nezůstane, jde jen done (#1727)', function (StopReason $stopReason) {
    $stream = recordingRelayStream();
    $relay = relayFor($stream);

    $relay(new TextDelta('Zítra máš volno.'));
    $relay(new ToolCallStart('call_1', 1, 'get_free_time'));
    $relay(new Done($stopReason));

    expect($stream->events)->toBe([['type' => 'done', 'stop_reason' => $stopReason->value]]);
})->with([StopReason::MaxTokens, StopReason::Refused, StopReason::ContextExceeded, StopReason::Unknown]);

it('přemýšlení jde oříznuté; prázdné, jen z mezer, se nepošle', function (string $text, array $expected) {
    $stream = recordingRelayStream();
    $relay = relayFor($stream);

    $relay(new TextDelta($text));
    $relay(new ToolCallStart('call_1', 1, 'get_free_time'));
    $relay(new Done(StopReason::ToolCall));

    expect(array_column($stream->events, 'text', 'type'))->toBe($expected);
})->with([
    'okraje' => ["  Mrknu na to.\n", ['thinking_delta' => 'Mrknu na to.']],
    'jen mezery' => [" \n ", []],
]);

it('volání bez textu přemýšlení nepošle', function () {
    $stream = recordingRelayStream();
    $relay = relayFor($stream);

    $relay(new ToolCallStart('call_1', 0, 'get_free_time'));
    $relay(new Done(StopReason::ToolCall));

    expect(array_column($stream->events, 'type'))->toBe(['done']);
});

it('gateway zprávu nepřevezme: konec volání stejně zkusí poslat', function () {
    $stream = recordingRelayStream(accepts: false);
    $relay = relayFor($stream);

    $relay(new TextDelta('Mrknu na to.'));
    $relay(new ToolCallStart('call_1', 1, 'get_free_time'));
    $relay(new Done(StopReason::ToolCall));

    expect(array_column($stream->events, 'type'))->toBe(['thinking_delta', 'done']);
});

it('tah, který sečetl peníze, nepošle text proudem ani jako přemýšlení, jen konec volání (#923)', function (StopReason $stopReason) {
    $stream = recordingRelayStream();
    $relay = relayFor($stream, withheld: true);

    $relay(new TextDelta('Dluží ti 8 470 Kč.'));
    $relay(new Done($stopReason));

    expect($stream->events)->toBe([['type' => 'done', 'stop_reason' => $stopReason->value]]);
})->with([StopReason::EndTurn, StopReason::ToolCall]);

it('volání, které teprve sčítá peníze, nepošle text ani jako přemýšlení, i když volá i jiný nástroj (#923)', function () {
    $stream = recordingRelayStream();
    $relay = relayFor($stream);

    $relay(new TextDelta('Odhadem 8 000 Kč, ověřím. '));
    $relay(new ToolCallStart('call_1', 1, 'get_free_time'));
    $relay(new ToolCallStart('call_2', 2, 'get_total'));
    $relay(new Done(StopReason::ToolCall));

    expect($stream->events)->toBe([['type' => 'done', 'stop_reason' => 'tool_call']]);
});

it('stažení textu relé přepošle, jen když se text proudem pustil; zadržený tah nic nestahuje (#1727)', function (bool $withheld, array $expected) {
    $stream = recordingRelayStream();
    $relay = relayFor($stream, withheld: $withheld);

    $relay(new TextRetracted);

    expect($stream->events)->toBe($expected);
})->with([
    'běžný tah' => [false, [['type' => 'text_retracted']]],
    'zadržený tah' => [true, []],
]);
