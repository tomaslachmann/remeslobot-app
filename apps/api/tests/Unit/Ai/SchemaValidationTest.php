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
    return new OutputSchema('summary', '{"type":"object","properties":{"summary":{"type":"string"}},"required":["summary"],"additionalProperties":false}');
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
    'pole navíc' => [['text' => 'Dobrý den.', 'price_item_id' => null, 'discount' => 10], 'discount'],
    'špatný typ' => [['text' => 1, 'price_item_id' => null], '/text'],
]);

it('vstup nestrict nástroje v odpovědi neověřuje', function () {
    expect(ReplyCheck::violations(schemaPrompt(strict: false), Reply::withToolCall('reply_customer', ['text' => 1])))->toBe([]);
});

it('odpověď se schématem: platný JSON podle schématu projde, jiný typ ani text ne', function () {
    $prompt = schemaPrompt(outputSchema: summarySchema());

    expect(ReplyCheck::violations($prompt, Reply::withText('{"summary":"Kape baterie."}')))->toBe([])
        ->and(ReplyCheck::violations($prompt, Reply::withText('{"summary":1}'))[0])->toStartWith('odpověď podle schématu `summary`: /summary')
        ->and(ReplyCheck::violations($prompt, Reply::withText('Kape baterie.'))[0])->toContain('není platný JSON');
});

it('useknutou ani odmítnutou odpověď neověřuje; neplatnost říká důvod zastavení', function (StopReason $stopReason) {
    expect(ReplyCheck::violations(schemaPrompt(outputSchema: summarySchema()), new Reply([new Text('{"summary":')], $stopReason)))->toBe([]);
})->with([StopReason::MaxTokens, StopReason::Refused]);

it('veřejný validátor ověří vstup nestrict nástroje stejným kódem', function () {
    expect(SchemaValidator::violations(REPLY_CUSTOMER_SCHEMA, '{"text":"Ahoj","price_item_id":null}'))->toBe([])
        ->and(SchemaValidator::violations(REPLY_CUSTOMER_SCHEMA, '{"text":"Ahoj"}'))->not->toBe([])
        ->and(SchemaValidator::violations(REPLY_CUSTOMER_SCHEMA, '[1]'))->toBe(['Hodnota musí být JSON objekt.']);
});

it('rozbité schéma odmítne už při sestavení nástroje i schématu odpovědi, s místem chyby', function (string $schema, string $error) {
    expect(fn () => new Tool('reply_customer', 'Odpoví zákazníkovi.', $schema))->toThrow(InvalidArgumentException::class, $error)
        ->and(fn () => new OutputSchema('summary', $schema))->toThrow(InvalidArgumentException::class, $error);
})->with([
    '$ref na neexistující definici' => ['{"type":"object","properties":{"a":{"$ref":"#/$defs/missing"}}}', 'v `/properties/a`'],
    'špatný regex v pattern' => ['{"type":"object","properties":{"a":{"type":"string","pattern":"(["}}}', 'pattern value must be a valid regex'],
    'neznámý typ' => ['{"type":"object","properties":{"a":{"type":"strin"}}}', 'invalid json type: strin'],
    'chyba hluboko v $defs' => ['{"type":"object","$defs":{"x":{"items":{"required":"a"}}}}', 'v `/$defs/x/items`'],
]);

it('platný $ref do $defs i kořene při sestavení projde', function () {
    $schema = '{"type":"object","properties":{"a":{"$ref":"#/$defs/a"},"b":{"type":"array","items":{"$ref":"#"}}},"$defs":{"a":{"type":"string"}}}';

    expect(new Tool('tree', 'Rekurzivní.', $schema))->toBeInstanceOf(Tool::class);
});

it('veřejný validátor rozbité schéma odmítne jako InvalidArgumentException, ne výjimkou knihovny', function () {
    expect(fn () => SchemaValidator::violations('{"type":"object","properties":{"a":{"$ref":"#/$defs/missing"}}}', '{"a":1}'))
        ->toThrow(InvalidArgumentException::class, 'Schéma je neplatné');
});
