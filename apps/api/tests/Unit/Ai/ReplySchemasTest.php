<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Message;
use App\Domain\Ai\ModelFailed;
use App\Domain\Ai\OutputSchema;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\StopReason;
use App\Domain\Ai\Text;
use App\Domain\Ai\Tool;

/*
 * Odpověď se vždy ověří lokálně proti schématům, jejichž dodržení poskytovatel slíbil (návrh §1.7):
 * FakeModel to dělá stejně jako skutečný adaptér (ten testuje TranslatorContractTest).
 */

function schemaPrompt(bool $strict = true, ?OutputSchema $outputSchema = null): Prompt
{
    return new Prompt('', [Message::user('Kolik stojí baterie?')], 'test', tools: [
        new Tool('reply_customer', 'Odpoví zákazníkovi.', '{"type":"object","properties":{"text":{"type":"string"},"price_item_id":{"type":["string","null"]}},"required":["text","price_item_id"],"additionalProperties":false}', $strict),
    ], outputSchema: $outputSchema);
}

function summarySchema(): OutputSchema
{
    return new OutputSchema('shrnuti', '{"type":"object","properties":{"shrnuti":{"type":"string"}},"required":["shrnuti"],"additionalProperties":false}');
}

it('vstup strict nástroje podle schématu projde', function () {
    $reply = Reply::withToolCall('reply_customer', ['text' => 'Dobrý den.', 'price_item_id' => null]);

    expect((new FakeModel([$reply]))->reply(schemaPrompt()))->toBe($reply);
});

it('vstup strict nástroje mimo schéma je selhání modelu', function (array $input) {
    expect(fn () => (new FakeModel([Reply::withToolCall('reply_customer', $input)]))->reply(schemaPrompt()))
        ->toThrow(ModelFailed::class, 'Vstup nástroje `reply_customer` neodpovídá schématu');
})->with([
    'chybí povinné pole' => [['text' => 'Dobrý den.']],
    'pole navíc' => [['text' => 'Dobrý den.', 'price_item_id' => null, 'sleva' => 10]],
    'špatný typ' => [['text' => 1, 'price_item_id' => null]],
]);

it('vstup nestrict nástroje neověřuje; ten ověří až ten, kdo nástroj provádí', function () {
    $reply = Reply::withToolCall('reply_customer', ['text' => 1]);

    expect((new FakeModel([$reply]))->reply(schemaPrompt(strict: false)))->toBe($reply);
});

it('odpověď se schématem ověří: platný JSON podle schématu projde, jiný text ne', function () {
    $valid = Reply::withText('{"shrnuti":"Kape baterie."}');

    expect((new FakeModel([$valid]))->reply(schemaPrompt(outputSchema: summarySchema())))->toBe($valid)
        ->and(fn () => (new FakeModel([Reply::withText('{"shrnuti":1}')]))->reply(schemaPrompt(outputSchema: summarySchema())))
        ->toThrow(ModelFailed::class, 'Odpověď podle schématu `shrnuti` neodpovídá schématu')
        ->and(fn () => (new FakeModel([Reply::withText('Kape baterie.')]))->reply(schemaPrompt(outputSchema: summarySchema())))
        ->toThrow(ModelFailed::class, 'není platný JSON');
});

it('useknutou ani odmítnutou odpověď neověřuje; neplatnost říká důvod zastavení', function (StopReason $stopReason) {
    $reply = new Reply([new Text('{"shrnuti":')], $stopReason);

    expect((new FakeModel([$reply]))->reply(schemaPrompt(outputSchema: summarySchema())))->toBe($reply);
})->with([StopReason::MaxTokens, StopReason::Refused]);
