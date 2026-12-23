<?php

use App\Domain\Ai\ModelFailed;
use GuzzleHttp\Psr7\PumpStream;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;

/*
 * Výpadek modelu (#83): port řekne, jestli volání selhalo proto, že poskytovatel nebo síť teď neodpovídá
 * (`ModelFailed::$unavailable`), nebo proto, že request odmítl. Proti fake HTTP přes port za firmu.
 */

uses(CleanDatabase::class);

const UNAVAILABLE_URL = 'https://api.anthropic.com/v1/messages';

beforeEach(function () {
    config([
        'ai.driver' => 'anthropic',
        'ai.model' => 'claude-haiku-5-5',
        'ai.anthropic.api_key' => 'test-anthropic-key',
        'ai.anthropic.max_retries' => 1,
    ]);
    Sleep::fake();
    $this->company = Companies::create('Bára instalace');
});

function unavailableFailure(): ModelFailed
{
    try {
        callModelFor(test()->company, handOverPrompt());
    } catch (ModelFailed $failure) {
        return $failure;
    }

    throw new LogicException('Volání mělo selhat.');
}

it('stav, který se opakuje, je po vyčerpání pokusů výpadek', function (int $status) {
    Http::fake([UNAVAILABLE_URL => Http::response(['type' => 'error', 'error' => ['type' => 'overloaded_error', 'message' => 'Overloaded']], $status)]);

    $failure = unavailableFailure();

    expect($failure->unavailable)->toBeTrue()
        ->and($failure->getMessage())->toBe("Anthropic: HTTP {$status}: Overloaded")
        ->and($failure->callId)->not->toBeNull();
    Http::assertSentCount(2);
})->with([408, 429, 500, 503, 529]);

it('odmítnutý request výpadek není', function (int $status) {
    Http::fake([UNAVAILABLE_URL => Http::response(['type' => 'error', 'error' => ['type' => 'invalid_request_error', 'message' => 'Odmítnuto']], $status)]);

    expect(unavailableFailure()->unavailable)->toBeFalse();
    Http::assertSentCount(1);
})->with([400, 401, 403, 404]);

it('spojení, které se nenaváže ani po opakování, je výpadek a zpráva příčiny zůstává', function () {
    $attempts = 0;
    Http::fake([UNAVAILABLE_URL => function () use (&$attempts) {
        $attempts++;

        throw new ConnectionException('Could not resolve host');
    }]);

    $failure = unavailableFailure();

    expect($failure->unavailable)->toBeTrue()
        ->and($failure->getMessage())->toBe('Anthropic: Could not resolve host')
        ->and($attempts)->toBe(2);
});

it('spojení, které padá uprostřed odpovědi i po opakování, je výpadek', function () {
    Http::fake([UNAVAILABLE_URL => fn () => Http::response(new PumpStream(fn () => throw new RuntimeException('spojení spadlo')), 200, ['Content-Type' => 'text/event-stream'])]);

    $failure = unavailableFailure();

    expect($failure->unavailable)->toBeTrue()
        ->and($failure->getMessage())->toBe('Anthropic: spojení spadlo');
    Http::assertSentCount(2);
});

it('odpověď, která není stream, ani chybná konfigurace výpadek nejsou', function () {
    Http::fake([UNAVAILABLE_URL => Http::response(['ok' => true], 200, ['Content-Type' => 'application/json'])]);
    expect(unavailableFailure()->unavailable)->toBeFalse();

    config(['ai.anthropic.api_key' => null]);
    expect(unavailableFailure()->unavailable)->toBeFalse();
});

it('chyba ohlášená uvnitř rozběhnutého streamu je výpadek, jen když ji poskytovatel hlásí jako přechodnou', function (string $type, bool $unavailable) {
    $events = [...array_slice(textTurnEvents('Dobrý den.'), 0, 3), ['type' => 'error', 'error' => ['type' => $type, 'message' => 'Chyba ve streamu']]];
    Http::fake([UNAVAILABLE_URL => Http::response(sse($events), 200, ['Content-Type' => 'text/event-stream'])]);

    $failure = unavailableFailure();

    expect($failure->unavailable)->toBe($unavailable)
        ->and($failure->getMessage())->toBe('Anthropic: Chyba ve streamu');
})->with([
    'přetížení' => ['overloaded_error', true],
    'chyba serveru' => ['api_error', true],
    'limit' => ['rate_limit_error', true],
    'odmítnutý request' => ['invalid_request_error', false],
    'neznámý druh' => ['something_new', false],
]);

it('stream uťatý bez důvodu zastavení je po vyčerpání pokusů výpadek', function () {
    Http::fake([UNAVAILABLE_URL => fn () => Http::response(sse(array_slice(textTurnEvents('Dobrý den.'), 0, 3)), 200, ['Content-Type' => 'text/event-stream'])]);

    $failure = unavailableFailure();

    expect($failure->unavailable)->toBeTrue()
        ->and($failure->getMessage())->toBe('Anthropic: stream skončil bez důvodu zastavení.');
    Http::assertSentCount(2);
});
