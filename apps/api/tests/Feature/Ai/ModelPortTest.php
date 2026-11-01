<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Internal\ModelCallNotRecorded;
use App\Domain\Ai\Message;
use App\Domain\Ai\Model;
use App\Domain\Ai\ModelFailed;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\StopReason;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolResult;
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
