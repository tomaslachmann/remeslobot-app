<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Internal\Recording\ModelCallNotRecorded;
use App\Domain\Ai\Message;
use App\Domain\Ai\Model;
use App\Domain\Ai\ModelFailed;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\StopReason;
use App\Domain\Ai\Stream\Event;
use App\Domain\Ai\Stream\TextDelta;
use App\Domain\Ai\ToolResult;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Tests\Support\CistaDatabaze;
use Tests\Support\Firmy;

/*
 * Port modelu, jak ho volá tah parťáka: za firmu v actingFor, bez transakce. Záznam volání
 * se commituje vlastním spojením, proto Integration.
 */

uses(CistaDatabaze::class);

beforeEach(function () {
    $this->firma = Firmy::vytvor('Hájek podlahy');
});

function prompt(string $text = 'Kolik stojí výměna baterie?', array $tools = []): Prompt
{
    return new Prompt(system: 'Jsi parťák řemeslníka.', messages: [Message::user($text)], purpose: 'test', tools: $tools);
}

it('vrací připravenou odpověď, streamuje ji a nevolá síť', function () {
    FakeModel::swap([Reply::withText('Dobrý den, jsem AI asistentka.')]);
    $events = [];

    $reply = callModelFor($this->firma, prompt(), function (Event $event) use (&$events) {
        $events[] = $event;
    });
    $chunks = array_map(fn (TextDelta $delta) => $delta->text, array_slice($events, 0, -1));

    expect($reply->text())->toBe('Dobrý den, jsem AI asistentka.')
        ->and($reply->stopReason)->toBe(StopReason::EndTurn)
        ->and(count($chunks))->toBeGreaterThan(1)
        ->and(implode('', $chunks))->toBe('Dobrý den, jsem AI asistentka.')
        ->and(end($events)->payload())->toBe(['type' => 'done', 'stop_reason' => 'end_turn']);

    Http::assertNothingSent();
});

it('vrací volání nástrojů volajícímu a ten pošle výsledek zpátky', function () {
    $fake = FakeModel::swap([
        Reply::withToolCall('preda_remeslnikovi', ['shrnuti' => 'Výměna baterie'], text: 'Předám to panu Hájkovi.', id: 'toolu_1'),
        function (Prompt $prompt): Reply {
            $result = $prompt->messages[2]->content[0];

            return Reply::withText($result instanceof ToolResult && $result->content === 'předáno' ? 'Hotovo, ozve se vám.' : 'Něco se pokazilo.');
        },
    ]);
    $first = prompt(tools: [handOverTool()]);

    $reply = callModelFor($this->firma, $first);

    expect($reply->stopReason)->toBe(StopReason::ToolCall)
        ->and($reply->toolCalls())->toHaveCount(1)
        ->and($reply->toolCalls()[0]->name)->toBe('preda_remeslnikovi')
        ->and($reply->toolCalls()[0]->input)->toBe(['shrnuti' => 'Výměna baterie']);

    $second = new Prompt(
        system: $first->system,
        messages: [...$first->messages, Message::assistant($reply), Message::toolResults(new ToolResult('toolu_1', 'předáno'))],
        purpose: 'test',
        tools: $first->tools,
    );

    expect(callModelFor($this->firma, $second)->text())->toBe('Hotovo, ozve se vám.')
        ->and($fake->prompts())->toHaveCount(2)
        ->and($fake->remaining())->toBe(0);
});

it('chybu, která není selháním modelu, zaznamená jako selhání a vyhodí beze změny', function () {
    FakeModel::swap([fn () => throw new TypeError('chyba v kódu')]);

    expect(fn () => callModelFor($this->firma, prompt()))->toThrow(TypeError::class, 'chyba v kódu')
        ->and(fn () => callModelFor($this->firma, prompt()))->toThrow(LogicException::class, 'nemá připravenou')
        ->and(DB::connection(Connections::RETENTION)->table('model_calls')->orderBy('id')->pluck('error')->all())
        ->toBe(['chyba v kódu', 'FakeModel nemá připravenou další odpověď (volání č. 2).']);
});

it('výjimku z $onEvent zaznamená jako přerušení volajícím', function () {
    FakeModel::swap([Reply::withText('Dobrý den, jsem AI.')]);

    expect(fn () => callModelFor($this->firma, prompt(), fn () => throw new RuntimeException('klient zavřel spojení')))
        ->toThrow(RuntimeException::class, 'klient zavřel spojení')
        ->and(DB::connection(Connections::RETENTION)->table('model_calls')->sole(['status', 'error']))
        ->toEqual((object) ['status' => 'failed', 'error' => 'Odpověď přerušil volající.']);
});

it('když se záznam nepovede uložit, odpověď se vrátí a obsah promptu neuteče do hlášení', function () {
    Exceptions::fake();
    FakeModel::swap([Reply::withText('Dobrý den.')]);
    $tajne = 'Volám z +420 603 118 427, Na Ořechovce 14';

    $reply = callModelFor($this->firma, new Prompt(
        system: 'Jsi parťák.',
        messages: [Message::user($tajne)],
        purpose: str_repeat('příliš dlouhý účel ', 10),
    ));

    expect($reply->text())->toBe('Dobrý den.')
        ->and($reply->callId)->toBeNull();
    Exceptions::assertReported(function (ModelCallNotRecorded $e) {
        return ! str_contains($e->getMessage(), '603 118 427')
            && ! str_contains($e->getMessage(), 'Ořechovce')
            && $e->getPrevious() === null;
    });
});

it('výjimku z $onEvent volajícího pošle dál beze změny, ne jako selhání modelu', function () {
    FakeModel::swap([Reply::withText('Dobrý den, jsem AI.')]);
    $prerusil = new RuntimeException('klient zavřel spojení');

    expect(fn () => callModelFor($this->firma, prompt(), fn () => throw $prerusil))
        ->toThrow(fn (RuntimeException $e) => expect($e)->toBe($prerusil));
});

it('volání bez firmy odmítne ještě před modelem a řekne proč; bez firmy smí jen eval', function () {
    $fake = FakeModel::swap([Reply::withText('Dobrý den.')]);

    expect(fn () => app(Model::class)->reply(prompt()))
        ->toThrow(LogicException::class, 'CompanyContext::actingFor()')
        ->and($fake->prompts())->toBe([]);
});

it('vrátí id záznamu volání', function () {
    FakeModel::swap([Reply::withText('Dobrý den.')]);

    $reply = callModelFor($this->firma, prompt());

    expect($reply->callId)->toBe(DB::connection(Connections::RETENTION)->table('model_calls')->sole()->id);
});

it('v tahu je nezaznamenané volání selháním: nástroje se nevrátí a stream skončí chybou', function () {
    Exceptions::fake();
    FakeModel::swap([Reply::withToolCall('preda_remeslnikovi', ['shrnuti' => 'Výměna baterie'])]);
    $events = [];
    $tah = new Prompt(
        system: 'Jsi parťák.',
        messages: [Message::user('Kape mi baterie.')],
        purpose: Prompt::PURPOSE_TURN,
        tools: [handOverTool()],
    );
    // Záznam se nepovede: delší retenci databáze odmítne.
    config(['ai.calls.retention_days' => 31]);

    $collect = function (Event $event) use (&$events) {
        $events[] = $event->payload();
    };

    expect(fn () => callModelFor($this->firma, $tah, $collect))->toThrow(ModelFailed::class, 'nepodařilo zaznamenat')
        ->and(DB::connection(Connections::RETENTION)->table('model_calls')->count())->toBe(0)
        ->and(end($events))->toBe(['type' => 'error', 'category' => 'not_recorded', 'message' => 'Odpověď modelu se nepodařilo uložit.'])
        ->and(array_column($events, 'type'))->not->toContain('done');
    Exceptions::assertReported(ModelCallNotRecorded::class);
});

it('selhání modelu ukončí stream událostí error s kategorií; detail chyby jde jen do záznamu', function () {
    FakeModel::swap([fn () => throw ModelFailed::because('Bedrock: HTTP 400: messages.1.content: tělo od poskytovatele')]);
    $events = [];

    $collect = function (Event $event) use (&$events) {
        $events[] = $event->payload();
    };

    expect(fn () => callModelFor($this->firma, prompt(), $collect))->toThrow(ModelFailed::class)
        ->and($events)->toBe([['type' => 'error', 'category' => 'provider', 'message' => 'Model teď neodpověděl.']])
        ->and(json_encode($events, JSON_UNESCAPED_UNICODE))->not->toContain('tělo od poskytovatele')
        ->and(DB::connection(Connections::RETENTION)->table('model_calls')->value('error'))
        ->toBe('Bedrock: HTTP 400: messages.1.content: tělo od poskytovatele');
});
