<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Message;
use App\Domain\Ai\ModelFailed;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\Thinking;
use App\Domain\Ai\Tool;
use App\Domain\Ai\Usage;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanySpends;
use Tests\Support\ModelCallRecords;

/*
 * Selhání logu nesmí shodit zápis útraty ani zaplacené volání (#233). Log je opravdu rozbitý: kanál
 * míří do souboru, který nejde otevřít, takže `Log::critical` i `report()` vyhodí výjimku.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    config(['logging.default' => 'broken', 'logging.channels.broken' => ['driver' => 'single', 'path' => '/proc/nonexistent/broken.log']]);
    Log::forgetChannel('broken');
    $this->errorLog = tempnam(sys_get_temp_dir(), 'spend-alarm');
    expect(fn () => Log::critical('rozbitý log'))->toThrow(UnexpectedValueException::class);
});

afterEach(function () {
    unlink($this->errorLog);
});

it('model mimo ceník: rozbitý log neshodí volání a záznam i útrata se zapíšou', function () {
    // Až v těle testu: PHPUnit si `error_log` nastavuje sám po setUp a na konci ho vrátí.
    ini_set('error_log', $this->errorLog);
    $a = Companies::create('Hájek podlahy');
    config(['ai.model' => 'model-mimo-cenik']);
    FakeModel::swap([Reply::withText('ok', new Usage(inputTokens: 1000))]);

    expect(ModelCallRecords::callFor($a)->text())->toBe('ok')
        ->and(ModelCallRecords::all())->toHaveCount(1)
        ->and(CompanySpends::costOf($a))->toBe(2000)
        ->and(file_get_contents($this->errorLog))->toContain('mimo ceník')->toContain($a->id);
});

it('selhaná transakce: rozbitý log neshodí volání, job se zařadí a útrata se dopíše', function () {
    ini_set('error_log', $this->errorLog);
    $a = Companies::create('Hájek podlahy');
    config(['ai.model' => 'claude-sonnet-5-5', 'ai.calls.retention_days' => 31]);
    FakeModel::swap([Reply::withText('ok', new Usage(inputTokens: 1000))]);

    expect(ModelCallRecords::callFor($a)->text())->toBe('ok')
        ->and(ModelCallRecords::all())->toHaveCount(0)
        ->and(CompanySpends::queue()->count())->toBe(1)
        ->and(file_get_contents($this->errorLog))->toContain('dopíše ji fronta')->toContain('"cost_microusd":2000');

    CompanySpends::work();

    expect(CompanySpends::costOf($a))->toBe(2000);
});

it('selhání kontroly schématu: rozbitý log útratu neztratí', function () {
    ini_set('error_log', $this->errorLog);
    $a = Companies::create('Hájek podlahy');
    config(['ai.model' => 'claude-sonnet-5-5']);
    FakeModel::swap([Reply::withToolCall('reply_customer', ['text' => 'Dobrý den.'], usage: new Usage(inputTokens: 1000))]);
    // Rozbitý `$ref` konstruktor nástroje nepustí: pojistka je pro schéma, které by kompilací proklouzlo.
    $tool = (new ReflectionClass(Tool::class))->newInstanceWithoutConstructor();
    (function () {
        [$this->name, $this->description, $this->strict] = ['reply_customer', 'Odpoví zákazníkovi.', true];
        $this->parametersSchema = '{"type":"object","properties":{"text":{"$ref":"#/$defs/chybi"}},"required":["text"]}';
    })->call($tool);

    expect(fn () => callModelFor($a, new Prompt('', [Message::user('Ahoj')], Prompt::PURPOSE_TURN, tools: [$tool])))
        ->toThrow(ModelFailed::class, 'kontrola schématu selhala')
        ->and(ModelCallRecords::all())->toHaveCount(1)
        ->and(CompanySpends::costOf($a))->toBe(2000);
    // Jen třída výjimky: zpráva může nést obsah.
    expect(file_get_contents($this->errorLog))->toContain('InvalidArgumentException')->not->toContain('Schéma je neplatné');
});

it('varování dekodéru: rozbitý log nezmění zaplacenou odpověď na selhání', function (array $settings, string $url, string $stream, int $cost) {
    ini_set('error_log', $this->errorLog);
    $a = Companies::create('Hájek podlahy');
    config($settings);
    Http::fake([$url => Http::response($stream, 200, ['Content-Type' => 'text/event-stream'])]);

    expect(callModelFor($a, new Prompt('', [Message::user('Ahoj')], 'test', thinking: Thinking::Off))->text())->toBe('Ahoj')
        ->and(ModelCallRecords::all()->sole()->status)->toBe('ok')
        ->and(CompanySpends::costOf($a))->toBe($cost)
        ->and(file_get_contents($this->errorLog))->not->toBe('');
})->with(function () {
    $anthropic = ['ai.driver' => 'anthropic', 'ai.model' => 'claude-haiku-5-5', 'ai.anthropic.api_key' => 'test-key', 'ai.anthropic.max_retries' => 0];
    $anthropicUrl = 'https://api.anthropic.com/v1/messages';
    $text = [
        ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']],
        ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => 'Ahoj']],
    ];
    $stop = ['type' => 'content_block_stop', 'index' => 0];
    $unknownDelta = ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'nova_delta']];

    yield 'Anthropic: neznámý důvod zastavení' => [$anthropic, $anthropicUrl, sse(stoppedEvents('nova_pricina', [...$text, $stop], inputTokens: 1000, outputTokens: 0)), 100];
    yield 'Anthropic: neznámá delta' => [$anthropic, $anthropicUrl, sse(stoppedEvents('end_turn', [...$text, $unknownDelta, $stop], inputTokens: 1000, outputTokens: 0)), 100];

    $start = sse([['type' => 'message_start', 'message' => ['usage' => ['input_tokens' => 1000, 'output_tokens' => 0, 'cache_creation_input_tokens' => 100, 'cache_creation' => ['ephemeral_5m_input_tokens' => 40]]]]]);
    yield 'Anthropic: neúplný rozpad cache' => [$anthropic, $anthropicUrl, $start.sse([...$text, $stop, ['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn'], 'usage' => ['output_tokens' => 0]], ['type' => 'message_stop']]), 113];

    $mistral = ['choices' => [['index' => 0, 'delta' => ['content' => 'Ahoj'], 'finish_reason' => 'nova_pricina']], 'usage' => ['prompt_tokens' => 1000, 'completion_tokens' => 0]];
    yield 'Mistral: neznámý důvod konce' => [
        ['ai.driver' => 'mistral', 'ai.model' => 'mistral-small-2603', 'ai.mistral.api_key' => 'test-key'],
        'https://api.eu.mistral.ai/v1/chat/completions',
        'data: '.json_encode($mistral, JSON_THROW_ON_ERROR)."\n\ndata: [DONE]\n\n",
        165,
    ];

    yield 'OpenAI Responses: neznámý důvod konce' => [
        ['ai.driver' => 'azure', 'ai.model' => 'gpt-6-luna', 'ai.azure.endpoint' => 'https://example.openai.azure.com/', 'ai.azure.api_key' => 'test-key', 'ai.azure.deployment' => 'luna-eu'],
        'https://example.openai.azure.com/openai/v1/responses',
        sse([
            ['type' => 'response.output_item.added', 'output_index' => 0, 'item' => ['type' => 'message', 'content' => []]],
            ['type' => 'response.output_text.delta', 'output_index' => 0, 'content_index' => 0, 'delta' => 'Ahoj'],
            ['type' => 'response.incomplete', 'response' => ['status' => 'incomplete', 'incomplete_details' => ['reason' => 'nova_pricina'], 'usage' => ['input_tokens' => 1000, 'output_tokens' => 0]]],
        ]),
        120,
    ];
});
