<?php

use App\Domain\Ai\Internal\Schemas\ReplyCheck;
use App\Domain\Ai\Message;
use App\Domain\Ai\OutputSchema;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\SchemaValidator;
use App\Domain\Ai\StopReason;
use App\Domain\Ai\Text;
use App\Domain\Ai\Tool;

/*
 * Odpověď se vždy ověří lokálně proti schématům, jejichž dodržení poskytovatel slíbil (návrh §1.7).
 * Kontrolu volá záznam volání pro každý adaptér (ModelCallRecordTest); vstup nestrict nástrojů
 * ověří ten, kdo nástroj provádí, stejným kódem přes SchemaValidator.
 */

const REPLY_CUSTOMER_SCHEMA = '{"type":"object","properties":{"text":{"type":"string"},"price_item_id":{"type":["string","null"]}},"required":["text","price_item_id"],"additionalProperties":false}';

function schemaPrompt(bool $strict = true, ?OutputSchema $outputSchema = null): Prompt
{
    return new Prompt('', [Message::user('Kolik stojí baterie?')], 'test', tools: [
        new Tool('reply_customer', 'Odpoví zákazníkovi.', REPLY_CUSTOMER_SCHEMA, $strict),
    ], outputSchema: $outputSchema);
}

function summarySchema(): OutputSchema
{
    return new OutputSchema('shrnuti', '{"type":"object","properties":{"shrnuti":{"type":"string"}},"required":["shrnuti"],"additionalProperties":false}');
}

it('vstup strict nástroje podle schématu projde', function () {
    $reply = Reply::withToolCall('reply_customer', ['text' => 'Dobrý den.', 'price_item_id' => null]);

    expect(ReplyCheck::violations(schemaPrompt(), $reply))->toBe([]);
});

it('vstup strict nástroje mimo schéma je porušení s cestou a důvodem', function (array $input, string $violation) {
    $violations = ReplyCheck::violations(schemaPrompt(), Reply::withToolCall('reply_customer', $input));

    expect($violations)->toHaveCount(1)
        ->and($violations[0])->toStartWith('vstup nástroje `reply_customer`: ')
        ->and($violations[0])->toContain($violation);
})->with([
    'chybí povinné pole' => [['text' => 'Dobrý den.'], 'price_item_id'],
    'pole navíc' => [['text' => 'Dobrý den.', 'price_item_id' => null, 'sleva' => 10], 'sleva'],
    'špatný typ' => [['text' => 1, 'price_item_id' => null], '/text'],
]);

it('vstup nestrict nástroje v odpovědi neověřuje', function () {
    expect(ReplyCheck::violations(schemaPrompt(strict: false), Reply::withToolCall('reply_customer', ['text' => 1])))->toBe([]);
});

it('odpověď se schématem: platný JSON podle schématu projde, jiný typ ani text ne', function () {
    $prompt = schemaPrompt(outputSchema: summarySchema());

    expect(ReplyCheck::violations($prompt, Reply::withText('{"shrnuti":"Kape baterie."}')))->toBe([])
        ->and(ReplyCheck::violations($prompt, Reply::withText('{"shrnuti":1}'))[0])->toStartWith('odpověď podle schématu `shrnuti`: /shrnuti')
        ->and(ReplyCheck::violations($prompt, Reply::withText('Kape baterie.'))[0])->toContain('není platný JSON');
});

it('useknutou ani odmítnutou odpověď neověřuje; neplatnost říká důvod zastavení', function (StopReason $stopReason) {
    expect(ReplyCheck::violations(schemaPrompt(outputSchema: summarySchema()), new Reply([new Text('{"shrnuti":')], $stopReason)))->toBe([]);
})->with([StopReason::MaxTokens, StopReason::Refused]);

it('veřejný validátor ověří vstup nestrict nástroje stejným kódem', function () {
    expect(SchemaValidator::violations(REPLY_CUSTOMER_SCHEMA, '{"text":"Ahoj","price_item_id":null}'))->toBe([])
        ->and(SchemaValidator::violations(REPLY_CUSTOMER_SCHEMA, '{"text":"Ahoj"}'))->not->toBe([])
        ->and(SchemaValidator::violations(REPLY_CUSTOMER_SCHEMA, '[1]'))->toBe(['Hodnota musí být JSON objekt.']);
});
