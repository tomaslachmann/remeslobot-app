<?php

use App\Domain\Ai\Internal\Spending\CompanySpendDay;
use App\Domain\Ai\ModelFailed;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\Stream\Event;
use App\Support\Tenancy\Connections;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\PumpStream;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Psr\Http\Message\StreamInterface;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\ModelCallRecords;

/*
 * Přerušený stream odpovědi (#83): spojení s poskytovatelem spadne uprostřed odpovědi a volání
 * se zopakuje. Proti fake HTTP přes port za firmu, jako v tahu parťáka; záznam volání a útrata
 * se commitují, proto Integration. Odmítnutý request před streamem testuje AnthropicTransportTest.
 */

uses(CleanDatabase::class);

const INTERRUPTED_URL = 'https://api.anthropic.com/v1/messages';

beforeEach(function () {
    config([
        'ai.driver' => 'anthropic',
        'ai.model' => 'claude-haiku-5-5',
        'ai.anthropic.api_key' => 'test-anthropic-key',
        'ai.anthropic.max_retries' => 2,
    ]);
    Sleep::fake();
    $this->company = Companies::create('Bára instalace');
});

function interruptedReply(?Closure $onEvent = null, ?Prompt $prompt = null): Reply
{
    return callModelFor(test()->company, $prompt ?? handOverPrompt(), $onEvent);
}

function wholeStream(string|StreamInterface $sse): PromiseInterface
{
    return Http::response($sse, 200, ['Content-Type' => 'text/event-stream']);
}

/**
 * Stream, který pošle začátek odpovědi a pak spojení spadne: další čtení těla vyhodí chybu.
 *
 * @param  list<array<string, mixed>>  $events  události, které stihly dorazit
 */
function brokenStream(array $events): PromiseInterface
{
    $reads = 0;
    $body = new PumpStream(function () use (&$reads, $events) {
        // Zarovnáno na velikost čtení, aby první čtení vrátilo začátek a až druhé spadlo.
        return $reads++ === 0 ? str_pad(sse($events), 8192, "\n") : throw new RuntimeException('spojení spadlo');
    });

    return wholeStream($body);
}

/**
 * Stream useknutý bez chyby: tělo skončí dřív, než poskytovatel řekne, proč odpověď končí.
 *
 * @param  list<array<string, mixed>>  $events
 */
function cutStream(array $events): PromiseInterface
{
    return wholeStream(sse($events));
}

/**
 * Začátek textové odpovědi bez konce: úvod zprávy s usage (50 vstupních, 1 výstupní) a kus textu.
 *
 * @return list<array<string, mixed>>
 */
function partialText(string $text): array
{
    return array_slice(textTurnEvents($text), 0, 3);
}

/**
 * Odpověď s voláním nástroje předání; `$whole = false` ji usekne uprostřed vstupu nástroje.
 *
 * @return list<array<string, mixed>>
 */
function handOverEvents(string $id, string $input, bool $whole = true): array
{
    $events = stoppedEvents('tool_use', [
        ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'tool_use', 'id' => $id, 'name' => 'hand_to_tradesman', 'input' => (object) []]],
        ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'input_json_delta', 'partial_json' => $input]],
        ['type' => 'content_block_stop', 'index' => 0],
    ], inputTokens: 50, outputTokens: 10);

    return $whole ? $events : array_slice($events, 0, 3);
}

/**
 * Útrata firmy za dnešek v mikrodolarech, jak ji vidí stropy.
 */
function spentMicroUsd(): int
{
    return (int) DB::connection(Connections::OWNER)->table((new CompanySpendDay)->getTable())
        ->where('company_id', test()->company->id)->sum('cost_microusd');
}

it('spojení přerušené uprostřed textu zopakuje a vrátí celou odpověď; z přerušeného pokusu nezbude nic', function () {
    Http::fakeSequence(INTERRUPTED_URL)
        ->pushResponse(brokenStream(partialText('Dobrý den, výměna bat')))
        ->pushResponse(wholeStream(sse(textTurnEvents('Dobrý den, výměna baterie stojí 1 200 Kč.'))));

    $reply = interruptedReply();

    $call = ModelCallRecords::all()->sole();
    expect($reply->text())->toBe('Dobrý den, výměna baterie stojí 1 200 Kč.')
        ->and($reply->content)->toHaveCount(1)
        ->and($call->status)->toBe('ok')
        ->and($call->id)->toBe($reply->callId)
        ->and(json_decode($call->response, true)['content'])->toBe([['kind' => 'text', 'text' => 'Dobrý den, výměna baterie stojí 1 200 Kč.']]);
    Http::assertSentCount(2);
    Sleep::assertSleptTimes(1);
});

it('útrata volání zahrne i přerušený pokus: tokeny i cena obou pokusů jsou v jednom záznamu a v útratě firmy', function () {
    Http::fakeSequence(INTERRUPTED_URL)
        ->pushResponse(brokenStream(partialText('Dobrý')))
        ->pushResponse(wholeStream(sse(textTurnEvents('Dobrý den.'))));

    $reply = interruptedReply();

    // Přerušený pokus: 50 vstupních a 1 výstupní token; dokončený: 50 a 10. Haiku 0,10 a 0,50 USD za milion.
    $call = ModelCallRecords::all()->sole();
    expect([$reply->usage->inputTokens, $reply->usage->outputTokens])->toBe([100, 11])
        ->and([$call->input_tokens, $call->output_tokens, $call->usage_state])->toBe([100, 11, 'complete'])
        ->and($call->cost_microusd)->toBe(16)
        ->and(spentMicroUsd())->toBe(16);
});

it('spojení přerušené uprostřed volání nástroje zopakuje a vrátí jediné volání nástroje, to z celého pokusu', function () {
    Http::fakeSequence(INTERRUPTED_URL)
        ->pushResponse(brokenStream(handOverEvents('toolu_cut', '{"summary":"Kape bat', whole: false)))
        ->pushResponse(wholeStream(sse(handOverEvents('toolu_whole', '{"summary":"Kape baterie"}'))));

    $reply = interruptedReply();

    expect($reply->toolCalls())->toHaveCount(1)
        ->and($reply->toolCalls()[0]->id)->toBe('toolu_whole')
        ->and($reply->toolCalls()[0]->input)->toBe(['summary' => 'Kape baterie'])
        ->and(ModelCallRecords::all()->sole()->response)->not->toContain('toolu_cut');
    Http::assertSentCount(2);
});

it('stream useknutý bez chyby dřív, než poskytovatel řekl proč, zopakuje stejně jako spadlé spojení', function () {
    Http::fakeSequence(INTERRUPTED_URL)
        ->pushResponse(cutStream(partialText('Dobrý')))
        ->pushResponse(wholeStream(sse(textTurnEvents('Dobrý den.'))));

    expect(interruptedReply()->text())->toBe('Dobrý den.');
    Http::assertSentCount(2);
});

it('celou odpověď neopakuje, i když pokusy zbývají', function () {
    Http::fake([INTERRUPTED_URL => fn () => wholeStream(sse(textTurnEvents('Dobrý den.')))]);

    expect(interruptedReply()->text())->toBe('Dobrý den.');
    Http::assertSentCount(1);
    Sleep::assertNeverSlept();
});

it('opakované přerušení po vyčerpání pokusů skončí stejnou chybou jako bez opakování a útrata všech pokusů se započte', function () {
    Http::fake([INTERRUPTED_URL => fn () => brokenStream(partialText('Dobrý'))]);

    expect(fn () => interruptedReply())->toThrow(ModelFailed::class, 'Anthropic: spojení spadlo');

    // Tři pokusy po 50 vstupních a 1 výstupním tokenu.
    $call = ModelCallRecords::all()->sole();
    expect([$call->status, $call->error, $call->response])->toBe(['failed', 'Anthropic: spojení spadlo', null])
        ->and([$call->input_tokens, $call->output_tokens, $call->usage_state])->toBe([150, 3, 'partial'])
        ->and($call->cost_microusd)->toBe(17)
        ->and(spentMicroUsd())->toBe(17);
    Http::assertSentCount(3);
    Sleep::assertSleptTimes(2);
});

it('useknutý stream po vyčerpání pokusů skončí chybou o chybějícím důvodu zastavení', function () {
    Http::fake([INTERRUPTED_URL => fn () => cutStream(array_slice(partialText('Dobrý'), 0, 1))]);

    expect(fn () => interruptedReply())->toThrow(ModelFailed::class, 'Anthropic: stream skončil bez důvodu zastavení.');
    Http::assertSentCount(3);
});

it('odmítnutý request a přerušený stream čerpají jeden společný počet opakování', function () {
    config(['ai.anthropic.max_retries' => 1]);
    Http::fakeSequence(INTERRUPTED_URL)
        ->push(['type' => 'error', 'error' => ['type' => 'overloaded_error', 'message' => 'Overloaded']], 529)
        ->pushResponse(brokenStream(partialText('Dobrý')))
        ->pushResponse(wholeStream(sse(textTurnEvents('Dobrý den.'))));

    expect(fn () => interruptedReply())->toThrow(ModelFailed::class, 'Anthropic: spojení spadlo');
    Http::assertSentCount(2);
});

it('s vypnutým opakováním přerušený stream neopakuje', function () {
    config(['ai.anthropic.max_retries' => 0]);
    Http::fake([INTERRUPTED_URL => fn () => brokenStream(partialText('Dobrý'))]);

    expect(fn () => interruptedReply())->toThrow(ModelFailed::class, 'Anthropic: spojení spadlo');
    Http::assertSentCount(1);
});

it('přerušení dřív, než cokoli odešlo volajícímu, zopakuje a volající dostane jen průběh celého pokusu', function () {
    Http::fakeSequence(INTERRUPTED_URL)
        ->pushResponse(brokenStream(array_slice(partialText('Dobrý'), 0, 2)))
        ->pushResponse(wholeStream(sse(textTurnEvents('Dobrý den.'))));
    $events = [];

    $reply = interruptedReply(function (Event $event) use (&$events) {
        $events[] = $event->payload();
    });

    expect($reply->text())->toBe('Dobrý den.')
        ->and($events)->toBe([['type' => 'text_delta', 'text' => 'Dobrý den.'], ['type' => 'done', 'stop_reason' => 'end_turn']]);
    Http::assertSentCount(2);
});

it('když už kus odpovědi odešel volajícímu, neopakuje: text nejde vzít zpět a volání selže jako dřív', function (Closure $first, string $error) {
    Http::fakeSequence(INTERRUPTED_URL)
        ->pushResponse($first())
        ->pushResponse(wholeStream(sse(textTurnEvents('Dobrý den.'))));
    $events = [];

    $collect = function (Event $event) use (&$events) {
        $events[] = $event->payload();
    };

    expect(fn () => interruptedReply($collect))->toThrow(ModelFailed::class, $error);

    expect($events)->toBe([
        ['type' => 'text_delta', 'text' => 'Dobrý'],
        ['type' => 'error', 'category' => 'provider', 'message' => 'Model teď neodpověděl.'],
    ])->and(ModelCallRecords::all()->sole()->status)->toBe('failed');
    Http::assertSentCount(1);
})->with([
    'spadlé spojení' => [fn () => brokenStream(partialText('Dobrý')), 'Anthropic: spojení spadlo'],
    'useknutý stream' => [fn () => cutStream(partialText('Dobrý')), 'Anthropic: stream skončil bez důvodu zastavení.'],
]);
