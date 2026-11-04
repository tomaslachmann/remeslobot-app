<?php

use App\Domain\Ai\Effort;
use App\Domain\Ai\Internal\ChatCompletions\ChatTranslator;
use App\Domain\Ai\Internal\Provider\Images;
use App\Domain\Ai\Internal\Provider\ProviderModel;
use App\Domain\Ai\Message;
use App\Domain\Ai\ModelFailed;
use App\Domain\Ai\OpaqueBlock;
use App\Domain\Ai\OutputSchema;
use App\Domain\Ai\PrefixSegment;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\StopReason;
use App\Domain\Ai\Stream\Event;
use App\Domain\Ai\Thinking;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Ai\ToolResult;
use Illuminate\Support\Facades\Storage;
use Tests\Support\RecordedTransport;

function chatEvent(array $data): string
{
    return 'data: '.json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)."\n\n";
}

function chatModel(string $stream, ?RecordedTransport &$transport = null): ProviderModel
{
    Storage::fake('images');
    $transport = new RecordedTransport($stream);

    return new ProviderModel('Mistral', new ChatTranslator('mistral-small-2603', 1024, new Images(Storage::disk('images'))), $transport);
}

it('převede stream textu, paralelních nástrojů a kumulativní usage do kanonického portu', function () {
    $stream = chatEvent(['choices' => [['index' => 0, 'delta' => ['content' => 'Zjišťuji.'], 'finish_reason' => null]]])
        .chatEvent(['choices' => [['index' => 0, 'delta' => ['tool_calls' => [
            ['index' => 0, 'id' => 'provider-long-id-1', 'function' => ['name' => 'lookup', 'arguments' => '{"x":']],
            ['index' => 1, 'id' => 'provider-long-id-2', 'function' => ['name' => 'ask', 'arguments' => '{']],
        ]], 'finish_reason' => null]], 'usage' => ['prompt_tokens' => 100, 'completion_tokens' => 3]])
        .chatEvent(['choices' => [['index' => 0, 'delta' => ['tool_calls' => [
            ['index' => 0, 'function' => ['arguments' => '1}']], ['index' => 1, 'function' => ['arguments' => '}']],
        ]], 'finish_reason' => 'tool_calls']], 'usage' => ['prompt_tokens' => 100, 'completion_tokens' => 8, 'prompt_tokens_details' => ['cached_tokens' => 40]]])
        ."data: [DONE]\n\n";
    $events = [];
    $reply = chatModel($stream)->reply(new Prompt('', [Message::user('Ahoj')], 'test'), function (Event $event) use (&$events) {
        $events[] = $event->payload();
    });
    expect($reply->text())->toBe('Zjišťuji.')
        ->and($reply->stopReason)->toBe(StopReason::ToolCall)
        ->and($reply->toolNames())->toBe(['lookup', 'ask'])
        ->and($reply->toolCalls()[0]->inputJson)->toBe('{"x":1}')
        ->and([$reply->usage->inputTokens, $reply->usage->outputTokens, $reply->usage->cacheReadTokens])->toBe([60, 8, 40])
        ->and(array_column($events, 'type'))->toContain('text_delta', 'tool_call_start', 'tool_call_end');
});

it('v celé historii vždy spáruje různá devítiznaková ID s výsledky a nemění obsah schématu', function () {
    Storage::fake('images');
    $reply = new Reply([
        new ToolCall('toolu-very-long', 'lookup', '{"empty":{}}'),
        new ToolCall('toolu-other', 'ask', '{}'),
    ], StopReason::ToolCall);
    $prompt = new Prompt('Systém', [Message::user('Ahoj'), Message::assistant($reply), Message::toolResults(
        new ToolResult('toolu-very-long', 'nalezeno'), new ToolResult('toolu-other', 'nedostupné', true),
    )], 'eval', tools: [new Tool('lookup', 'Hledej', '{"type":"object","properties":{}}', strict: true)],
        outputSchema: new OutputSchema('answer', '{"type":"object","properties":{}}'), thinking: Thinking::Off, stablePrefix: [PrefixSegment::short('Prefix')]);
    $translator = new ChatTranslator('mistral-small-2603', 1024, new Images(Storage::disk('images')));
    $first = json_decode($translator->request($prompt)->body, true, flags: JSON_THROW_ON_ERROR);
    $second = json_decode($translator->request($prompt)->body, true, flags: JSON_THROW_ON_ERROR);
    $calls = $first['messages'][2]['tool_calls'];
    expect($first)->toBe($second)
        ->and($first['messages'][0]['content'])->toBe("Prefix\n\nSystém")
        ->and($calls[0]['id'])->toMatch('/^[A-Za-z0-9]{9}$/')
        ->and($calls[1]['id'])->toMatch('/^[A-Za-z0-9]{9}$/')->not->toBe($calls[0]['id'])
        ->and($first['messages'][3]['tool_call_id'])->toBe($calls[0]['id'])
        ->and($first['messages'][4]['tool_call_id'])->toBe($calls[1]['id'])
        ->and($first['messages'][4]['content'])->toBe('Chyba nástroje: nedostupné')
        ->and($calls[0]['function']['arguments'])->toBe('{"empty":{}}')
        ->and($first['reasoning_effort'])->toBe('none')
        ->and($first['tools'][0]['function']['strict'])->toBeTrue()
        ->and($first['response_format']['json_schema']['strict'])->toBeTrue()
        ->and($first['response_format']['type'])->toBe('json_schema')
        ->and($translator->request($prompt)->body)->toContain('"properties":{}');
});

it('odmítne useknutý stream a předá podporu režimů stejným portem', function () {
    $model = chatModel(chatEvent(['choices' => [['index' => 0, 'delta' => ['content' => 'Část'], 'finish_reason' => null]]]));
    expect(fn () => $model->reply(new Prompt('', [Message::user('Ahoj')], 'test')))->toThrow(ModelFailed::class, 'bez důvodu zastavení')
        ->and(fn () => $model->assertSupports(Thinking::Off, Effort::Low))->not->toThrow(ModelFailed::class);
});

it('složí průběžné myšlenkové bloky a při dalším volání je vrátí v pořadí', function () {
    $stream = chatEvent(['choices' => [['index' => 0, 'delta' => ['content' => [['type' => 'thinking', 'thinking' => [['type' => 'text', 'text' => 'První ']]]]], 'finish_reason' => null]]])
        .chatEvent(['choices' => [['index' => 0, 'delta' => ['content' => [['type' => 'thinking', 'thinking' => [['type' => 'text', 'text' => 'druhá']]], ['type' => 'text', 'text' => 'Výsledek']]], 'finish_reason' => 'stop']]]);
    $reply = chatModel($stream)->reply(new Prompt('', [Message::user('Kolik?')], 'test'));
    expect($reply->text())->toBe('Výsledek')
        ->and($reply->content[0])->toBeInstanceOf(OpaqueBlock::class)
        ->and(json_decode($reply->content[0]->json, true)['thinking'])->toBe([['type' => 'text', 'text' => 'První '], ['type' => 'text', 'text' => 'druhá']]);
    Storage::fake('images');
    $translator = new ChatTranslator('mistral-small-2603', 1024, new Images(Storage::disk('images')));
    $request = json_decode($translator->request(new Prompt('', [Message::user('Kolik?'), Message::assistant($reply), Message::user('A dál?')], 'test'))->body, true);
    expect($request['messages'][1]['content'][0]['thinking'][1]['text'])->toBe('druhá')
        ->and($request['messages'][1]['content'][1]['text'])->toBe('Výsledek');
});

it('přijme volání bez nepovinného indexu a u nejednoznačné delty nesplete nástroje', function () {
    $first = ['choices' => [['index' => 0, 'delta' => ['tool_calls' => [['id' => 'abcdefghi', 'function' => ['name' => 'lookup', 'arguments' => '{']]]], 'finish_reason' => null]]];
    $last = ['choices' => [['index' => 0, 'delta' => ['tool_calls' => [['function' => ['arguments' => '}']]]], 'finish_reason' => 'tool_calls']]];
    $reply = chatModel(chatEvent($first).chatEvent($last))->reply(new Prompt('', [Message::user('Ahoj')], 'test'));
    expect($reply->toolCalls()[0]->inputJson)->toBe('{}');
    $first['choices'][0]['delta']['tool_calls'][] = ['id' => 'bcdefghij', 'function' => ['name' => 'ask', 'arguments' => '{']];
    expect(fn () => chatModel(chatEvent($first).chatEvent($last))->reply(new Prompt('', [Message::user('Ahoj')], 'test')))
        ->toThrow(ModelFailed::class, 'Nejednoznačná delta');
});

it('přijme argumenty jako objekt a chybové ukončení nevrátí jako úspěšnou odpověď', function () {
    $calls = ['choices' => [['index' => 0, 'delta' => ['tool_calls' => [['id' => 'abcdefghi', 'function' => ['name' => 'lookup', 'arguments' => (object) []]]]], 'finish_reason' => 'tool_calls']]];
    $reply = chatModel(chatEvent($calls))->reply(new Prompt('', [Message::user('Ahoj')], 'test'));
    expect($reply->toolCalls()[0]->inputJson)->toBe('{}');
    $error = ['choices' => [['index' => 0, 'delta' => ['content' => 'Část'], 'finish_reason' => 'error']]];
    expect(fn () => chatModel(chatEvent($error))->reply(new Prompt('', [Message::user('Ahoj')], 'test')))
        ->toThrow(ModelFailed::class, 'ukončil stream chybou');
});
