<?php

use App\Domain\Ai\StopReason;
use App\Domain\Ai\Stream\Done;
use App\Domain\Ai\Stream\Failed;
use App\Domain\Ai\Stream\FailureCategory;
use App\Domain\Ai\Stream\TextDelta;
use App\Domain\Conversation\Stream\ConversationStream;
use App\Domain\Conversation\Stream\Gateway\GatewayConfig;
use App\Domain\Conversation\Stream\Gateway\GatewayStream;
use App\Domain\Conversation\Stream\Off\StreamOff;
use App\Domain\Conversation\Stream\StreamMessage;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;
use Tests\Support\Contracts;

/*
 * Stream do aplikace řemeslníka (#219): zprávy podle slovníku `events/conversation.json` předá
 * API gateway interním požadavkem se sdíleným tajemstvím. Stream nic nezaručuje: selhání gateway
 * je `false`, ne výjimka. Bez `GATEWAY_URL` je stream vypnutý.
 */

const GATEWAY = 'http://gateway.test:8080';

/** Validátor slovníku streamu: zná i slovník událostí modelu, na který slovník odkazuje. */
function conversationValidator(): Validator
{
    $validator = new Validator;
    $validator->resolver()?->registerRaw(Contracts::read('events/model.json'), 'https://contract.remeslobot/events/model.json');

    return $validator;
}

it('zpráva jde gateway na adresu firmy a uživatele s tajemstvím; převzetí je true', function () {
    Http::fake([GATEWAY.'/*' => Http::response(null, 202)]);
    $message = StreamMessage::entryAdded(3);

    expect((new GatewayStream(GATEWAY.'/', 'tajne'))->publish('0195AAAA-0000-7000-8000-000000000001', '0195BBBB-0000-7000-8000-000000000002', $message))->toBeTrue();

    Http::assertSent(fn (Request $request) => $request->url() === GATEWAY.'/internal/conversation/0195aaaa-0000-7000-8000-000000000001/0195bbbb-0000-7000-8000-000000000002'
        && $request->method() === 'POST'
        && $request->hasHeader('Authorization', 'Bearer tajne')
        && $request->data() === $message);
});

it('gateway zprávu nepřevezme nebo neodpovídá: false a varování bez tajemství, žádná výjimka', function (Closure $response) {
    Http::fake([GATEWAY.'/*' => $response]);
    Log::spy();

    expect((new GatewayStream(GATEWAY, 'tajne'))->publish('firma', 'uzivatel', StreamMessage::entryAdded(1)))->toBeFalse();

    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context) => ! str_contains(json_encode($context, JSON_THROW_ON_ERROR), 'tajne'));
})->with([
    'odmítnutí' => fn () => Http::response(null, 401),
    'výpadek' => fn () => throw new ConnectionException('Connection refused'),
]);

it('bez adresy gateway je stream vypnutý, s adresou jde přes gateway', function () {
    config(['services.gateway.url' => null]);
    expect(app(ConversationStream::class))->toBeInstanceOf(StreamOff::class)
        ->and(app(ConversationStream::class)->publish('firma', 'uzivatel', StreamMessage::entryAdded(1)))->toBeFalse();

    config(['services.gateway.url' => GATEWAY, 'services.gateway.secret' => 'tajne']);
    expect(app(ConversationStream::class))->toBeInstanceOf(GatewayStream::class);
});

it('adresa gateway bez tajemství je chyba konfigurace, ne tichý stream bez přihlášení', function (?string $secret) {
    config(['services.gateway.url' => GATEWAY, 'services.gateway.secret' => $secret]);

    expect(fn () => GatewayConfig::stream())->toThrow(InvalidArgumentException::class, 'GATEWAY_RELAY_SECRET');
})->with(['chybí' => null, 'prázdné' => '']);

it('každá zpráva streamu odpovídá slovníku events/conversation.json', function (array $message) {
    $validator = conversationValidator();
    $result = $validator->validate(json_decode(json_encode($message, JSON_THROW_ON_ERROR)), Contracts::read('events/conversation.json'));

    expect($result->isValid())->toBeTrue(json_encode($result->error() !== null ? (new ErrorFormatter)->format($result->error()) : [], JSON_UNESCAPED_UNICODE));
})->with([
    'text_delta' => fn () => StreamMessage::turnEvent('tah-1', new TextDelta('Zítra máš ')),
    'thinking_delta' => fn () => StreamMessage::thinkingDelta('tah-1', 'Mrknu do kalendáře.'),
    'done' => fn () => StreamMessage::turnEvent('tah-1', new Done(StopReason::EndTurn)),
    'error' => fn () => StreamMessage::turnEvent('tah-1', new Failed(FailureCategory::Provider)),
    'entry_added' => fn () => StreamMessage::entryAdded(3),
    'proposal_raised' => fn () => StreamMessage::proposalRaised(),
    'entries_erased' => fn () => StreamMessage::entriesErased(),
]);

it('zpráva o novém návrhu a o výmazu nenese nic než druh: slovník jiná pole nepustí (ADR 0040)', function (array $message, string $type, string $field) {
    $withData = ['type' => $type, $field => '0195aaaa-0000-7000-8000-000000000001'];
    $validator = conversationValidator();

    expect($message)->toBe(['type' => $type])
        ->and($validator->validate(json_decode(json_encode($withData, JSON_THROW_ON_ERROR)), Contracts::read('events/conversation.json'))->isValid())->toBeFalse();
})->with([
    'nový návrh' => fn () => [StreamMessage::proposalRaised(), 'proposal_raised', 'proposal_id'],
    'výmaz' => fn () => [StreamMessage::entriesErased(), 'entries_erased', 'person_id'],
]);

it('slovník streamu pustí do aplikace z tahu jen přemýšlení, text_delta, done a error', function () {
    $validator = conversationValidator();
    $toolCall = ['type' => 'turn_event', 'turn_id' => 'tah-1', 'event' => ['type' => 'tool_call_start', 'tool_call_id' => 'call_1', 'index' => 0, 'name' => 'get_free_time']];

    expect($validator->validate(json_decode(json_encode($toolCall, JSON_THROW_ON_ERROR)), Contracts::read('events/conversation.json'))->isValid())->toBeFalse();
});
