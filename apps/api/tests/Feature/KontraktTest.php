<?php

use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\AssertionFailedError;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Kontrakt;

/**
 * Kontrakt sestavený jen pro test, ve tvaru, jaký píše Scramble
 * (odpovědi 404 a 422 přes `$ref`, 204 bez těla).
 */
function testovaciKontrakt(): string
{
    $schemaOdpovedi = fn (array $schema) => ['description' => '', 'content' => ['application/json' => ['schema' => $schema]]];
    $zakazka = ['$ref' => '#/components/schemas/Zakazka'];

    $soubor = tempnam(sys_get_temp_dir(), 'kontrakt');
    file_put_contents($soubor, json_encode([
        'openapi' => '3.1.0',
        'info' => ['title' => 'Test', 'version' => '0'],
        'paths' => [
            '/jobs' => [
                'get' => ['responses' => [
                    '200' => $schemaOdpovedi(['type' => 'array', 'items' => [
                        'allOf' => [$zakazka, ['type' => 'object', 'properties' => ['stav' => ['type' => 'string']], 'required' => ['stav']]],
                    ]]),
                ]],
            ],
            '/jobs/{job}' => [
                'get' => ['responses' => [
                    '200' => $schemaOdpovedi($zakazka),
                    '404' => ['$ref' => '#/components/responses/ModelNotFoundException'],
                    '422' => ['$ref' => '#/components/responses/ValidationException'],
                ]],
                'delete' => ['responses' => [
                    '204' => ['description' => 'Smazáno'],
                ]],
            ],
        ],
        'components' => [
            'schemas' => [
                'Zakazka' => [
                    'type' => 'object',
                    'properties' => ['id' => ['type' => 'integer'], 'nazev' => ['type' => 'string']],
                    'required' => ['id', 'nazev'],
                ],
            ],
            'responses' => [
                'ModelNotFoundException' => $schemaOdpovedi([
                    'type' => 'object',
                    'properties' => ['message' => ['type' => 'string']],
                    'required' => ['message'],
                ]),
                'ValidationException' => $schemaOdpovedi([
                    'type' => 'object',
                    'properties' => [
                        'message' => ['type' => 'string'],
                        'errors' => ['type' => 'object', 'additionalProperties' => ['type' => 'array', 'items' => ['type' => 'string']]],
                    ],
                    'required' => ['message', 'errors'],
                ]),
            ],
        ],
    ], JSON_THROW_ON_ERROR));

    return $soubor;
}

/**
 * @return TestResponse<Response>
 */
function jsonOdpoved(mixed $telo, int $status = 200): TestResponse
{
    return TestResponse::fromBaseResponse(response()->json($telo, $status));
}

beforeEach(function () {
    $this->kontrakt = testovaciKontrakt();
});

afterEach(function () {
    unlink($this->kontrakt);
});

it('ověří odpověď cesty s parametrem', function () {
    Kontrakt::odpovida(jsonOdpoved(['id' => 1, 'nazev' => 'Koupelna']), 'GET', '/jobs/{job}', $this->kontrakt);

    expect(fn () => Kontrakt::odpovida(jsonOdpoved(['id' => 'jedna', 'nazev' => 'Koupelna']), 'GET', '/jobs/{job}', $this->kontrakt))
        ->toThrow(AssertionFailedError::class, 'neodpovídá kontraktu');
});

it('rozbalí odpověď zapsanou přes $ref', function () {
    Kontrakt::odpovida(jsonOdpoved(['message' => 'Neplatná data.', 'errors' => ['nazev' => ['Povinné.']]], 422), 'GET', '/jobs/{job}', $this->kontrakt);
    Kontrakt::odpovida(jsonOdpoved(['message' => 'Nenalezeno.'], 404), 'GET', '/jobs/{job}', $this->kontrakt);

    expect(fn () => Kontrakt::odpovida(jsonOdpoved(['message' => 'Neplatná data.'], 422), 'GET', '/jobs/{job}', $this->kontrakt))
        ->toThrow(AssertionFailedError::class, 'neodpovídá kontraktu');
});

it('odpověď bez těla v kontraktu ověří jako prázdné tělo', function () {
    Kontrakt::odpovida(TestResponse::fromBaseResponse(response()->noContent()), 'DELETE', '/jobs/{job}', $this->kontrakt);

    expect(fn () => Kontrakt::odpovida(jsonOdpoved(['smazano' => true], 204), 'DELETE', '/jobs/{job}', $this->kontrakt))
        ->toThrow(AssertionFailedError::class, 'nečeká tělo');
});

it('odmítne pole, které kontrakt nezná, i ve sdíleném schématu a v allOf', function () {
    $puvodni = file_get_contents($this->kontrakt);

    expect(fn () => Kontrakt::odpovida(jsonOdpoved(['id' => 1, 'nazev' => 'Koupelna', 'navic' => 1]), 'GET', '/jobs/{job}', $this->kontrakt))
        ->toThrow(AssertionFailedError::class, 'neodpovídá kontraktu');

    Kontrakt::odpovida(jsonOdpoved([['id' => 1, 'nazev' => 'Koupelna', 'stav' => 'nová']]), 'GET', '/jobs', $this->kontrakt);

    expect(fn () => Kontrakt::odpovida(jsonOdpoved([['id' => 1, 'nazev' => 'Koupelna', 'stav' => 'nová', 'navic' => 1]]), 'GET', '/jobs', $this->kontrakt))
        ->toThrow(AssertionFailedError::class, 'neodpovídá kontraktu')
        ->and(file_get_contents($this->kontrakt))->toBe($puvodni);
});

it('mapa s additionalProperties zůstane otevřená', function () {
    Kontrakt::odpovida(
        jsonOdpoved(['message' => 'Neplatná data.', 'errors' => ['nazev' => ['Povinné.'], 'cena' => ['Číslo.']]], 422),
        'GET', '/jobs/{job}', $this->kontrakt,
    );

    expect(fn () => Kontrakt::odpovida(jsonOdpoved(['message' => 'Neplatná data.', 'errors' => ['nazev' => ['Povinné.']], 'navic' => 1], 422), 'GET', '/jobs/{job}', $this->kontrakt))
        ->toThrow(AssertionFailedError::class, 'neodpovídá kontraktu');
});

it('chybějící kontrakt ohlásí srozumitelně', function () {
    expect(fn () => Kontrakt::odpovida(jsonOdpoved(['status' => 'ok']), 'GET', '/health', '/neexistuje/openapi.json'))
        ->toThrow(AssertionFailedError::class, 'Kontrakt /neexistuje/openapi.json chybí');
});
