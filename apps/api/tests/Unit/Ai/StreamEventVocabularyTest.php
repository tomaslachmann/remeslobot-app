<?php

use App\Domain\Ai\StopReason;
use App\Domain\Ai\Stream\Done;
use App\Domain\Ai\Stream\Event;
use App\Domain\Ai\Stream\Failed;
use App\Domain\Ai\Stream\FailureCategory;
use App\Domain\Ai\Stream\TextDelta;
use App\Domain\Ai\Stream\ToolCallDelta;
use App\Domain\Ai\Stream\ToolCallEnd;
use App\Domain\Ai\Stream\ToolCallStart;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;

/*
 * Události streamu portu odpovídají slovníku událostí v `packages/contracts/events/model.json`,
 * který čte i gateway a mobil.
 */

function modelEventSchema(): string
{
    $openApi = getenv('OPENAPI_CONTRACT');
    $contracts = is_string($openApi) && $openApi !== '' ? dirname($openApi) : __DIR__.'/../../../../../packages/contracts';

    return (string) file_get_contents($contracts.'/events/model.json');
}

it('každá událost portu odpovídá slovníku událostí', function (Event $event) {
    $validator = new Validator;
    $result = $validator->validate(json_decode(json_encode($event->payload(), JSON_THROW_ON_ERROR)), json_decode(modelEventSchema()));

    expect($result->isValid())->toBeTrue(json_encode($result->error() !== null ? (new ErrorFormatter)->format($result->error()) : [], JSON_UNESCAPED_UNICODE));
})->with([
    'text_delta' => fn () => new TextDelta('Dobrý den'),
    'tool_call_start' => fn () => new ToolCallStart('call_1', 2, 'preda_remeslnikovi'),
    'tool_call_delta' => fn () => new ToolCallDelta(2, '{"shrnuti":'),
    'tool_call_end' => fn () => new ToolCallEnd(2),
    'done' => fn () => new Done(StopReason::ToolCall),
    'error: poskytovatel' => fn () => new Failed(FailureCategory::Provider),
    'error: nezaznamenáno' => fn () => new Failed(FailureCategory::NotRecorded),
]);

it('slovník zná všechny doménové důvody zastavení', function () {
    $schema = json_decode(modelEventSchema(), true);

    expect($schema['$defs']['done']['properties']['stop_reason']['enum'])->toBe(array_column(StopReason::cases(), 'value'));
});

it('slovník zná všechny kategorie selhání', function () {
    $schema = json_decode(modelEventSchema(), true);

    expect($schema['$defs']['error']['properties']['category']['enum'])->toBe(array_column(FailureCategory::cases(), 'value'));
});
