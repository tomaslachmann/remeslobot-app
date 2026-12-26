<?php

use Opis\JsonSchema\Errors\ErrorFormatter;
use Tests\Support\Contracts;

/*
 * Kontrakt služby voice a Laravelu pro telefon (#1008): schémata `packages/contracts/phone` jdou načíst
 * a příklady v nich, které mají v TypeScriptu typ (`src/phone/phone.test.ts`), jim odpovídají.
 */

/** @return array<string, mixed> chyby podle cesty, prázdné = odpovídá */
function phoneContractErrors(string $definition, mixed $data): array
{
    [$file, $name] = explode('#', $definition);
    $result = Contracts::validator()->validate($data, "https://contract.remeslobot/phone/{$file}.json#/\$defs/{$name}");

    return $result->error() === null ? [] : (new ErrorFormatter)->format($result->error());
}

/** @return non-empty-list<stdClass> */
function phoneContractExamples(string $definition): array
{
    [$file, $name] = explode('#', $definition);

    return json_decode(Contracts::read("phone/{$file}.json"), flags: JSON_THROW_ON_ERROR)->{'$defs'}->{$name}->examples;
}

it('příklady odpovídají schématu', function (string $definition) {
    foreach (phoneContractExamples($definition) as $example) {
        expect(phoneContractErrors($definition, $example))->toBe([]);
    }
})->with([
    'open-call#request',
    'open-call#declined',
    'open-call#answered',
    'call-tool#request',
    'call-tool#response',
    'transcript#utterance',
    'transcript#reply',
    'transcript#recorded',
    'end-call#request',
    'error#unauthorized',
    'error#not_found',
    'error#unprocessable',
]);

it('odpověď na začátek hovoru je odmítnutí, nebo převzatý hovor', function () {
    expect(phoneContractErrors('open-call#response', phoneContractExamples('open-call#declined')[0]))->toBe([])
        ->and(phoneContractErrors('open-call#response', phoneContractExamples('open-call#answered')[0]))->toBe([])
        ->and(phoneContractErrors('open-call#response', (object) ['answer' => true]))->not->toBe([]);
});

it('schéma odmítne, co kontrakt nedovoluje', function (string $definition, Closure $change) {
    [$data] = phoneContractExamples($definition);
    $change($data);

    expect(phoneContractErrors($definition, $data))->not->toBe([]);
})->with([
    'číslo není E.164' => ['open-call#request', fn (stdClass $call) => $call->caller_number = '420777123456'],
    'čas není RFC 3339' => ['open-call#request', fn (stdClass $call) => $call->started_at = '19. 11. 2026 14:00'],
    'čas není v UTC' => ['open-call#request', fn (stdClass $call) => $call->started_at = '2026-11-19T14:00:00+01:00'],
    'ID hovoru se znakem, který mění cestu' => ['open-call#request', fn (stdClass $call) => $call->call_id = 'hovor/1'],
    'prázdné ID hovoru' => ['open-call#request', fn (stdClass $call) => $call->call_id = ''],
    'ID hovoru delší než 255 znaků' => ['open-call#request', fn (stdClass $call) => $call->call_id = str_repeat('a', 256)],
    'číslo řemeslníka chybí místo null' => ['open-call#answered', function (stdClass $call) {
        unset($call->tradesman_phone);
    }],
    'pole nástroje jako seznam z prázdného pole PHP' => ['open-call#answered', fn (stdClass $call) => $call->session->tools[0]->parameters_schema->properties = []],
    'mozek bez konfigurace relace' => ['open-call#answered', fn (stdClass $call) => $call->session = null],
    'hovor jen se zápisem bez konfigurace relace' => ['open-call#answered', fn (stdClass $call) => [$call->variant, $call->session] = ['record_only', null]],
    'hovor bez mozku s konfigurací relace' => ['open-call#answered', fn (stdClass $call) => $call->variant = 'no_brain'],
    'nástroj ve tvaru OpenAI' => ['open-call#answered', function (stdClass $call) {
        [$tool] = $call->session->tools;
        $call->session->tools = [(object) ['type' => 'function', 'name' => $tool->name, 'description' => $tool->description, 'parameters' => $tool->parameters_schema]];
    }],
    'nástroj s polem poskytovatele navíc' => ['open-call#answered', fn (stdClass $call) => $call->session->tools[0]->type = 'function'],
    'oprava bez místa pro důvod' => ['open-call#answered', fn (stdClass $call) => $call->session->repair->heard = 'Oprav větu {sentence}.'],
    'oprava bez místa pro větu' => ['open-call#answered', fn (stdClass $call) => $call->session->repair->unheard = 'Odpověz znovu: {reason}.'],
    'argumenty nástroje jako seznam' => ['call-tool#request', fn (stdClass $call) => $call->input = []],
    'promluva mimo řadu hovoru' => ['transcript#utterance', fn (stdClass $utterance) => $utterance->seq = 0],
    'zamítnutá věta bez důvodu' => ['transcript#reply', function (stdClass $reply) {
        unset($reply->sentences[1]->reason);
    }],
    'vyslovená věta bez textu' => ['transcript#reply', fn (stdClass $reply) => $reply->sentences[0]->text = ''],
    'odpověď bez času' => ['transcript#reply', function (stdClass $reply) {
        unset($reply->started_at);
    }],
    'odpověď bez vět' => ['transcript#reply', fn (stdClass $reply) => $reply->sentences = []],
    'nedoručená promluva v jiném tvaru než u zápisu' => ['end-call#request', function (stdClass $end) {
        unset($end->undelivered->utterances[0]->speech_ended_at);
    }],
    'konec bez vynechaných seq' => ['end-call#request', function (stdClass $end) {
        unset($end->skipped_seqs);
    }],
    'vynechané seq dvakrát' => ['end-call#request', fn (stdClass $end) => $end->skipped_seqs = [3, 3]],
    'vynechané seq mimo řadu hovoru' => ['end-call#request', fn (stdClass $end) => $end->skipped_seqs = [0]],
    'záznam ze zálohy bez volaného čísla' => ['end-call#request', function (stdClass $end) {
        unset($end->fallback->called_number);
    }],
    'cena jako desetinné číslo' => ['end-call#request', fn (stdClass $end) => $end->spend->brain->cost_microusd = 0.041],
]);

it('podpis požadavku odpovídá vektorům a stejné tělo na jiné cestě má jiný podpis', function () {
    /** @var array{secret: string, vectors: non-empty-list<array{timestamp: string, method: string, path: string, body: string, signature: string}>} $file */
    $file = json_decode(Contracts::read('signatures/voice-request.json'), true, flags: JSON_THROW_ON_ERROR);

    foreach ($file['vectors'] as $vector) {
        expect(hash_hmac('sha256', "{$vector['timestamp']}\n{$vector['method']}\n{$vector['path']}\n{$vector['body']}", $file['secret']))->toBe($vector['signature']);
    }
    $sameBody = array_column(array_filter($file['vectors'], fn (array $vector) => $vector['body'] === $file['vectors'][0]['body']), 'signature');
    expect($sameBody)->toHaveCount(3)->and(array_unique($sameBody))->toHaveCount(3);
});
