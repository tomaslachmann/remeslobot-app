<?php

use App\Domain\Ai\Image;
use App\Domain\Ai\Message;
use App\Domain\Ai\OpaqueBlock;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\Role;
use App\Domain\Ai\StopReason;
use App\Domain\Ai\Text;
use App\Domain\Ai\ToolCall;
use App\Domain\Ai\ToolResult;

/*
 * Tvar rozhovoru je invariant Promptu: na odpověď s voláním nástrojů navazuje zpráva s právě
 * jejich výsledky, v pořadí, bez textu.
 */

function twoCalls(): Message
{
    return Message::assistant(new Reply([new Text('Hledám.'), new ToolCall('call_1', 'a', '{}'), new ToolCall('call_2', 'b', '{}')], StopReason::ToolCall));
}

function conversation(Message ...$messages): Prompt
{
    return new Prompt(system: '', messages: array_values($messages), purpose: 'test');
}

it('přijme rozhovor, kde výsledky odpovídají voláním předchozí odpovědi', function () {
    $prompt = conversation(
        Message::user('Ahoj'),
        twoCalls(),
        Message::toolResults(new ToolResult('call_1', 'x'), new ToolResult('call_2', 'y', isError: true)),
        Message::assistant(Reply::withText('Hotovo.')),
        Message::user('Díky'),
    );

    expect($prompt->messages)->toHaveCount(5);
});

it('odmítne rozhovor, který porušuje tvar', function (Closure $messages, string $error) {
    expect(fn () => conversation(...$messages()))->toThrow(InvalidArgumentException::class, $error);
})->with([
    'chybí výsledek' => [fn () => [Message::user('Ahoj'), twoCalls(), Message::toolResults(new ToolResult('call_1', 'x'))], 'právě výsledky volání call_1, call_2'],
    'jiné pořadí' => [fn () => [Message::user('Ahoj'), twoCalls(), Message::toolResults(new ToolResult('call_2', 'y'), new ToolResult('call_1', 'x'))], 'v tomto pořadí'],
    'text mezi výsledky' => [fn () => [Message::user('Ahoj'), twoCalls(), new Message(Role::User, [new ToolResult('call_1', 'x'), new ToolResult('call_2', 'y'), new Text('a ještě')])], 'nic jiného'],
    'výsledek bez volání' => [fn () => [Message::user('Ahoj'), Message::toolResults(new ToolResult('call_1', 'x'))], 'žádné nástroje nevolala'],
    'konec bez výsledků' => [fn () => [Message::user('Ahoj'), twoCalls()], 'bez výsledků'],
]);

it('blok, který do zprávy role nepatří, odmítne', function (Role $role, Closure $block) {
    expect(fn () => new Message($role, [$block()]))->toThrow(InvalidArgumentException::class, 'nepatří do zprávy');
})->with([
    'volání od uživatele' => [Role::User, fn () => new ToolCall('call_1', 'a', '{}')],
    'neprůhledný blok od uživatele' => [Role::User, fn () => new OpaqueBlock('{}', 'anthropic-messages', 'm')],
    'výsledek od modelu' => [Role::Assistant, fn () => new ToolResult('call_1', 'x')],
    'obrázek od modelu' => [Role::Assistant, fn () => new Image('image/png', 'a.png', str_repeat('0', 64))],
]);
