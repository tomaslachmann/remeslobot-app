<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Internal\ModelCall;
use App\Domain\Ai\Internal\ModelCallNotRecorded;
use App\Domain\Ai\Message;
use App\Domain\Ai\Model;
use App\Domain\Ai\ModelFailed;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\StopReason;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolResult;
use App\Domain\Ai\Usage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;

function prompt(string $text = 'Kolik stojí výměna baterie?', array $tools = []): Prompt
{
    return new Prompt(system: 'Jsi parťák řemeslníka.', messages: [Message::user($text)], purpose: 'test', tools: $tools);
}

function handOverTool(): Tool
{
    return new Tool('preda_remeslnikovi', 'Předá dotaz řemeslníkovi.', [
        'type' => 'object',
        'properties' => ['shrnuti' => ['type' => 'string']],
        'required' => ['shrnuti'],
    ]);
}

it('vrací připravenou odpověď, streamuje ji a nevolá síť', function () {
    FakeModel::swap([Reply::withText('Dobrý den, jsem AI asistentka.')]);
    $chunks = [];

    $reply = app(Model::class)->reply(prompt(), function (string $chunk) use (&$chunks) {
        $chunks[] = $chunk;
    });

    expect($reply->text())->toBe('Dobrý den, jsem AI asistentka.')
        ->and($reply->stopReason)->toBe(StopReason::EndTurn)
        ->and(count($chunks))->toBeGreaterThan(1)
        ->and(implode('', $chunks))->toBe('Dobrý den, jsem AI asistentka.');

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
    $model = app(Model::class);
    $first = prompt(tools: [handOverTool()]);

    $reply = $model->reply($first);

    expect($reply->stopReason)->toBe(StopReason::ToolUse)
        ->and($reply->toolCalls())->toHaveCount(1)
        ->and($reply->toolCalls()[0]->name)->toBe('preda_remeslnikovi')
        ->and($reply->toolCalls()[0]->input)->toBe(['shrnuti' => 'Výměna baterie']);

    $second = new Prompt(
        system: $first->system,
        messages: [...$first->messages, Message::assistant($reply), Message::toolResults(new ToolResult('toolu_1', 'předáno'))],
        purpose: 'test',
        tools: $first->tools,
    );

    expect($model->reply($second)->text())->toBe('Hotovo, ozve se vám.')
        ->and($fake->prompts())->toHaveCount(2)
        ->and($fake->remaining())->toBe(0);
});

it('selže hlasitě, když fake nemá připravenou odpověď', function () {
    FakeModel::swap();

    app(Model::class)->reply(prompt());
})->throws(ModelFailed::class, 'nemá připravenou');

it('zaznamená každé volání: vstup, výstup, model, latenci, tokeny a cenu', function () {
    config(['ai.model' => 'eu.anthropic.claude-haiku-5-5', 'ai.calls.retention_days' => 30]);
    FakeModel::swap([Reply::withText('Jsem AI.', new Usage(inputTokens: 1000, outputTokens: 200, cacheReadTokens: 500))]);

    app(Model::class)->reply(new Prompt(
        system: 'Jsi parťák.',
        messages: [Message::user('Dobrý den')],
        purpose: 'tah',
        companyId: '0192f3a0-0000-7000-8000-000000000001',
    ));

    $call = DB::connection('pgsql_log')->table('model_calls')->sole();

    expect($call->company_id)->toBe('0192f3a0-0000-7000-8000-000000000001')
        ->and($call->purpose)->toBe('tah')
        ->and($call->provider)->toBe('fake')
        ->and($call->model)->toBe('eu.anthropic.claude-haiku-5-5')
        ->and($call->status)->toBe('ok')
        ->and($call->stop_reason)->toBe('end_turn')
        ->and(json_decode($call->request, true)['messages'][0]['content'][0]['text'])->toBe('Dobrý den')
        ->and(json_decode($call->response, true)['content'][0]['text'])->toBe('Jsem AI.')
        ->and($call->input_tokens)->toBe(1000)
        ->and($call->output_tokens)->toBe(200)
        ->and($call->cache_read_tokens)->toBe(500)
        // 1000 × 0,11 + 200 × 0,55 + 500 × 0,011 = 225,5 µUSD
        ->and($call->cost_microusd)->toBe(226)
        ->and($call->latency_ms)->toBeGreaterThanOrEqual(0)
        ->and($call->first_text_ms)->not->toBeNull();
});

it('zaznamená i selhání a výjimku pošle dál', function () {
    FakeModel::swap([fn () => throw ModelFailed::because('poskytovatel nedostupný')]);

    expect(fn () => app(Model::class)->reply(prompt()))->toThrow(ModelFailed::class, 'poskytovatel nedostupný');

    $call = DB::connection('pgsql_log')->table('model_calls')->sole();
    expect($call->status)->toBe('failed')
        ->and($call->error)->toBe('poskytovatel nedostupný')
        ->and($call->response)->toBeNull()
        ->and($call->cost_microusd)->toBeNull();
});

it('model mimo ceník zaznamená bez ceny', function () {
    config(['ai.model' => 'nejaky-jiny-model']);
    FakeModel::swap([Reply::withText('Ahoj', new Usage(inputTokens: 10, outputTokens: 5))]);

    app(Model::class)->reply(prompt());

    expect(DB::connection('pgsql_log')->table('model_calls')->value('cost_microusd'))->toBeNull();
});

it('záznam selhání přežije rollback transakce volajícího', function () {
    FakeModel::swap([fn () => throw ModelFailed::because('poskytovatel nedostupný')]);

    try {
        DB::transaction(fn () => app(Model::class)->reply(prompt()));
    } catch (ModelFailed) {
        // volající transakci vrátil
    }

    expect(ModelCall::query()->where('status', 'failed')->count())->toBe(1);
});

it('když se záznam nepovede uložit, odpověď se vrátí a obsah promptu neuteče do hlášení', function () {
    Exceptions::fake();
    FakeModel::swap([Reply::withText('Dobrý den.')]);
    $tajne = 'Volám z +420 603 118 427, Na Ořechovce 14';

    $reply = app(Model::class)->reply(new Prompt(
        system: 'Jsi parťák.',
        messages: [Message::user($tajne)],
        purpose: str_repeat('příliš dlouhý účel ', 10),
    ));

    expect($reply->text())->toBe('Dobrý den.');
    Exceptions::assertReported(function (ModelCallNotRecorded $e) {
        return ! str_contains($e->getMessage(), '603 118 427')
            && ! str_contains($e->getMessage(), 'Ořechovce')
            && $e->getPrevious() === null;
    });
});
