<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Message;
use App\Domain\Ai\Model;
use App\Domain\Ai\OutputSchema;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Ai\StopReason;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Ai\ToolResult;
use App\Domain\Assistant\ClaimChecks\ClaimCheck;
use PHPUnit\Framework\AssertionFailedError;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\BlindFake\Exemptions;
use Tests\Support\Assistant\ReplyTurns;

/*
 * Slepý fake model (#1661): fake smí v odpovědi použít jen identifikátory, které jsou v promptu, který dostal.
 * Test jde přes skutečný port modelu a ovladač `fake` z kontejneru, tedy stejnou cestou jako každý jiný test.
 * Kontrola musí umět selhat, jinak by nic nehlídala.
 */

const BLIND_JOB = '7f3c2a10-5b6d-4e8f-9a01-2c3d4e5f6a7b';
const BLIND_PERSON = '0d9e8f7a-6b5c-4d3e-8f2a-1b0c9d8e7f6a';
const BLIND_CURSOR = 'eyJrIjoiam9iIiwibyI6MjB9';

/** Tah s dřívějším voláním nástroje: model v něm viděl výsledek `$result`. */
function blindPrompt(string $result = '{"ok":true}', ?string $tool = null): Prompt
{
    $earlier = [Message::user('Ukaž zakázky.')];

    if ($result !== '') {
        $call = new ToolCall('call_1', 'list_records', '{}');
        $earlier = [
            ...$earlier,
            Message::assistant(new Reply([$call], StopReason::ToolCall)),
            Message::toolResults(new ToolResult('call_1', $result)),
        ];
    }

    return new Prompt(system: 'Jsi Bára.', messages: $earlier, purpose: Prompt::PURPOSE_EVAL, tools: $tool === null ? [] : [new Tool('get_record', $tool, '{"type":"object"}')]);
}

/**
 * Model pošle `$input` v `get_record`; vrátí, co slepý fake nahlásil.
 *
 * @param  array<string, mixed>  $input
 * @return list<string>
 */
function blindSends(array $input, Prompt $prompt): array
{
    FakeModel::swap([Reply::withToolCall('get_record', $input)]);
    app(Model::class)->reply($prompt);

    return array_map(fn ($violation) => $violation->id, BlindFake::takeViolations());
}

it('nahlásí UUID, které v promptu není', function () {
    expect(blindSends(['id' => BLIND_JOB], blindPrompt()))->toBe([BLIND_JOB]);
});

it('pustí UUID z výsledku nástroje v promptu', function () {
    expect(blindSends(['id' => BLIND_JOB], blindPrompt('{"jobs":[{"id":"'.BLIND_JOB.'"}]}')))->toBe([]);
});

it('porovná UUID bez ohledu na velikost písmen', function () {
    expect(blindSends(['id' => strtoupper(BLIND_JOB)], blindPrompt('{"id":"'.BLIND_JOB.'"}')))->toBe([]);
});

it('hlídá i UUID uvnitř adresy záznamu', function () {
    expect(blindSends(['address' => 'people/'.BLIND_PERSON], blindPrompt('{"id":"'.BLIND_JOB.'"}')))->toBe([BLIND_PERSON])
        ->and(blindSends(['address' => 'people/'.BLIND_PERSON], blindPrompt('{"address":"people\/'.BLIND_PERSON.'"}')))->toBe([]);
});

it('hlídá UUID hluboko ve vnořeném vstupu', function () {
    expect(blindSends(['items' => [['job' => ['id' => BLIND_JOB]]]], blindPrompt()))->toBe([BLIND_JOB]);
});

it('nahlásí kurzor, window_id a place_id, které v promptu nejsou', function () {
    expect(blindSends(['cursor' => BLIND_CURSOR], blindPrompt()))->toBe([BLIND_CURSOR])
        ->and(blindSends(['window_id' => 'win_2026-11-12T08-00_a1b2c3d4'], blindPrompt()))->toBe(['win_2026-11-12T08-00_a1b2c3d4'])
        ->and(blindSends(['place_id' => 'ChIJ3S-JXmauEmsRUcIaWtf4MzE'], blindPrompt()))->toBe(['ChIJ3S-JXmauEmsRUcIaWtf4MzE']);
});

it('pustí kurzor z výsledku nástroje, i když JSON escapuje lomítka', function () {
    $cursor = 'eyJrIjoi/am9i+Ijo2MH0=';

    expect(blindSends(['cursor' => $cursor], blindPrompt('{"next_cursor":"'.str_replace('/', '\/', $cursor).'"}')))->toBe([]);
});

it('pustí id z popisu nástroje, systému i zprávy člověka', function () {
    expect(blindSends(['id' => BLIND_JOB], blindPrompt('', 'Příklad id: '.BLIND_JOB)))->toBe([])
        ->and(blindSends(['id' => BLIND_JOB], new Prompt('Firma '.BLIND_JOB, [Message::user('Ahoj')], Prompt::PURPOSE_EVAL)))->toBe([])
        ->and(blindSends(['id' => BLIND_JOB], new Prompt('Jsi Bára.', [Message::user('Zakázka '.BLIND_JOB)], Prompt::PURPOSE_EVAL)))->toBe([]);
});

it('nepovažuje za identifikátor obyčejný text, čísla a data', function () {
    $input = ['note' => 'Zítra v osm přijedu s materiálem na koupelnu u Nováků', 'amount' => 123456, 'when' => '2026-11-12T08:00:00+01:00', 'kind' => 'cancel_calendar_entry', 'mail' => 'jana.novakova@example.com'];

    expect(blindSends($input, blindPrompt()))->toBe([]);
});

it('dlouhý řetězec bez mezer (cesta, IBAN) bere za id, dokud ho test oprávněně nezná', function () {
    $path = 'storage/receipts/2026/11/uctenka.pdf';

    expect(blindSends(['file' => $path], blindPrompt()))->toBe([$path]);

    BlindFake::knows($path, 'cestu k příloze zná z nahrání souboru');

    expect(blindSends(['file' => $path], blindPrompt()))->toBe([]);
});

it('pustí id ze schématu výstupu', function () {
    $prompt = new Prompt('Jsi Bára.', [Message::user('Ahoj')], Prompt::PURPOSE_EVAL, outputSchema: new OutputSchema('answer', '{"type":"object","properties":{"job":{"enum":["'.BLIND_JOB.'"]}}}'));

    expect(blindSends(['id' => BLIND_JOB], $prompt))->toBe([]);
});

it('pustí id, o kterém test výslovně řekl, že ho zná, a bez důvodu to odmítne', function () {
    BlindFake::knows(BLIND_JOB, 'test hlídá pevné id z přípravy');

    expect(blindSends(['id' => BLIND_JOB], blindPrompt()))->toBe([])
        ->and(fn () => BlindFake::knows(BLIND_PERSON, ' '))->toThrow(InvalidArgumentException::class);
});

it('nález shodí test na konci, když test není na seznamu výjimek', function () {
    FakeModel::swap([Reply::withToolCall('get_record', ['id' => BLIND_JOB])]);
    app(Model::class)->reply(blindPrompt());

    expect(fn () => BlindFake::finish())->toThrow(AssertionFailedError::class, 'Slepý fake: fake poslal id, které v promptu není: `'.BLIND_JOB.'` ve volání `get_record`');
});

it('seznam výjimek drží jen existující soubory s důvodem a TODO na ticket', function () {
    expect(Exemptions::listed())->toBeArray();

    foreach (Exemptions::listed() as $file => $reason) {
        expect(base_path($file))->toBeFile()
            ->and($reason)->toMatch('/TODO\(#\d+\)/');
    }
});

it('nález kontroly odchozího textu potvrdí při opakování s týmž vstupem sám a jen jednou, skript ho nevidí (#2381)', function () {
    $check = fn (string $text): Prompt => new Prompt(system: '', messages: [Message::user($text)], purpose: Prompt::PURPOSE_EVAL, outputSchema: new OutputSchema(ClaimCheck::SCHEMA, json_encode(StrictSchema::object([
        'checked' => ['type' => 'array', 'items' => StrictSchema::object(['quote' => ['type' => 'string'], 'reason' => ['type' => 'string'], 'is_finding' => ['type' => 'boolean']])],
    ]), JSON_THROW_ON_ERROR)));
    $model = FakeModel::swap([ReplyTurns::checkFinds('první'), ReplyTurns::checkFinds('druhý'), ReplyTurns::checkPasses(), ReplyTurns::checkPasses()]);
    $ask = fn (string $text): string => app(Model::class)->reply($check($text))->text();

    expect($ask('a'))->toContain('první')
        ->and($ask('a'))->toContain('první')
        // Třetí stejné volání už opakování není, odpoví skript.
        ->and($ask('a'))->toContain('druhý')
        // Jiný vstup po nálezu není jeho opakování.
        ->and($ask('b'))->toBe(ReplyTurns::checkPasses()->text())
        ->and($ask('a'))->toBe(ReplyTurns::checkPasses()->text())
        ->and($model->prompts())->toHaveCount(4)
        ->and($model->remaining())->toBe(0);
});
