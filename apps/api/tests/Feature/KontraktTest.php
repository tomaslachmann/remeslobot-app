<?php

use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\AssertionFailedError;
use Tests\Support\Contract\ContractFixture;
use Tests\Support\Kontrakt;

beforeEach(function () {
    $this->kontrakt = ContractFixture::create();
});

afterEach(function () {
    unlink($this->kontrakt);
});

it('ověří odpověď cesty s parametrem', function () {
    Kontrakt::odpovida(ContractFixture::response(['id' => 1, 'nazev' => 'Koupelna']), 'GET', '/jobs/{job}', $this->kontrakt);

    expect(fn () => Kontrakt::odpovida(ContractFixture::response(['id' => 'jedna', 'nazev' => 'Koupelna']), 'GET', '/jobs/{job}', $this->kontrakt))
        ->toThrow(AssertionFailedError::class, 'neodpovídá kontraktu');
});

it('rozbalí odpověď zapsanou přes $ref', function () {
    Kontrakt::odpovida(ContractFixture::response(['message' => 'Neplatná data.', 'errors' => ['nazev' => ['Povinné.']]], 422), 'GET', '/jobs/{job}', $this->kontrakt);
    Kontrakt::odpovida(ContractFixture::response(['message' => 'Nenalezeno.'], 404), 'GET', '/jobs/{job}', $this->kontrakt);

    expect(fn () => Kontrakt::odpovida(ContractFixture::response(['message' => 'Neplatná data.'], 422), 'GET', '/jobs/{job}', $this->kontrakt))
        ->toThrow(AssertionFailedError::class, 'neodpovídá kontraktu');
});

it('odpověď bez těla v kontraktu ověří jako prázdné tělo', function () {
    Kontrakt::odpovida(TestResponse::fromBaseResponse(response()->noContent()), 'DELETE', '/jobs/{job}', $this->kontrakt);

    expect(fn () => Kontrakt::odpovida(ContractFixture::response(['smazano' => true], 204), 'DELETE', '/jobs/{job}', $this->kontrakt))
        ->toThrow(AssertionFailedError::class, 'nečeká tělo');
});

it('odmítne pole, které kontrakt nezná, i ve sdíleném schématu a v allOf', function () {
    $puvodni = file_get_contents($this->kontrakt);

    expect(fn () => Kontrakt::odpovida(ContractFixture::response(['id' => 1, 'nazev' => 'Koupelna', 'navic' => 1]), 'GET', '/jobs/{job}', $this->kontrakt))
        ->toThrow(AssertionFailedError::class, 'neodpovídá kontraktu');

    Kontrakt::odpovida(ContractFixture::response([['id' => 1, 'nazev' => 'Koupelna', 'stav' => 'nová']]), 'GET', '/jobs', $this->kontrakt);

    expect(fn () => Kontrakt::odpovida(ContractFixture::response([['id' => 1, 'nazev' => 'Koupelna', 'stav' => 'nová', 'navic' => 1]]), 'GET', '/jobs', $this->kontrakt))
        ->toThrow(AssertionFailedError::class, 'neodpovídá kontraktu')
        ->and(file_get_contents($this->kontrakt))->toBe($puvodni);
});

it('mapa s additionalProperties zůstane otevřená', function () {
    Kontrakt::odpovida(
        ContractFixture::response(['message' => 'Neplatná data.', 'errors' => ['nazev' => ['Povinné.'], 'cena' => ['Číslo.']]], 422),
        'GET', '/jobs/{job}', $this->kontrakt,
    );

    expect(fn () => Kontrakt::odpovida(ContractFixture::response(['message' => 'Neplatná data.', 'errors' => ['nazev' => ['Povinné.']], 'navic' => 1], 422), 'GET', '/jobs/{job}', $this->kontrakt))
        ->toThrow(AssertionFailedError::class, 'neodpovídá kontraktu');
});

it('chybějící kontrakt ohlásí srozumitelně', function () {
    expect(fn () => Kontrakt::odpovida(ContractFixture::response(['status' => 'ok']), 'GET', '/health', '/neexistuje/openapi.json'))
        ->toThrow(AssertionFailedError::class, 'Kontrakt /neexistuje/openapi.json chybí');
});

it('rekurzivní potomky kontroluje stejně přísně jako kořen', function () {
    $valid = ['name' => 'root', 'children' => [['name' => 'child', 'children' => [['name' => 'leaf', 'children' => []]]]]];
    Kontrakt::odpovida(ContractFixture::response($valid), 'GET', '/tree', $this->kontrakt);
    $valid['children'][0]['children'][0]['extra'] = true;
    expect(fn () => Kontrakt::odpovida(ContractFixture::response($valid), 'GET', '/tree', $this->kontrakt))
        ->toThrow(AssertionFailedError::class, 'neodpovídá kontraktu');
});

it('samotný type object zůstane otevřený', function () {
    Kontrakt::odpovida(ContractFixture::response(['libovolne' => 123]), 'GET', '/free', $this->kontrakt);
    Kontrakt::odpovida(ContractFixture::response(['libovolne' => 123]), 'GET', '/free-ref', $this->kontrakt);
});

it('uzavře i vzájemně rekurzivní komponenty', function () {
    $valid = ['second' => ['first' => ['second' => (object) []]]];
    Kontrakt::odpovida(ContractFixture::response($valid), 'GET', '/mutual', $this->kontrakt);
    $valid['second']['first']['extra'] = true;
    expect(fn () => Kontrakt::odpovida(ContractFixture::response($valid), 'GET', '/mutual', $this->kontrakt))
        ->toThrow(AssertionFailedError::class, 'neodpovídá kontraktu');
});

it('rekurzivní skládání zachová pole všech větví a odmítne neznámá', function () {
    $tree = ['name' => 'root', 'children' => [['name' => 'child', 'children' => []]]];
    Kontrakt::odpovida(ContractFixture::response($tree), 'GET', '/tree-composed', $this->kontrakt);
    $tree['children'][0]['extra'] = true;
    expect(fn () => Kontrakt::odpovida(ContractFixture::response($tree), 'GET', '/tree-composed', $this->kontrakt))
        ->toThrow(AssertionFailedError::class, 'neodpovídá kontraktu');
});

it('uzavírá cyklické odkazy ve skládání i přes alias', function (array $schemas, array $valid, array $invalid) {
    $document = json_decode(file_get_contents($this->kontrakt), true, flags: JSON_THROW_ON_ERROR);
    $document['components']['schemas'] = [...$document['components']['schemas'], ...$schemas];
    $document['paths']['/recursive'] = ['get' => ['responses' => ['200' => [
        'description' => '', 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Root']]],
    ]]]];
    file_put_contents($this->kontrakt, json_encode($document, JSON_THROW_ON_ERROR));
    Kontrakt::odpovida(ContractFixture::response($valid), 'GET', '/recursive', $this->kontrakt);
    expect(fn () => Kontrakt::odpovida(ContractFixture::response($invalid), 'GET', '/recursive', $this->kontrakt))
        ->toThrow(AssertionFailedError::class, 'neodpovídá kontraktu');
})->with([
    'nullable Scramble' => [
        ['Root' => ['type' => 'object', 'properties' => ['children' => ['type' => 'array', 'items' => ['anyOf' => [['$ref' => '#/components/schemas/Root'], ['type' => 'null']]]]]]],
        ['children' => [['children' => [null]]]],
        ['children' => [['children' => [], 'extra' => true]]],
    ],
    'alias' => [
        ['Root' => ['type' => 'object', 'properties' => ['children' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Alias']]]], 'Alias' => ['$ref' => '#/components/schemas/Root']],
        ['children' => [['children' => []]]],
        ['children' => [['children' => [], 'extra' => true]]],
    ],
    'allOf reference' => [
        ['Root' => ['type' => 'object', 'properties' => ['next' => ['allOf' => [['$ref' => '#/components/schemas/Root']], 'description' => 'next']]]],
        ['next' => (object) []],
        ['next' => ['extra' => true]],
    ],
    'recursive composed base' => [
        ['Root' => ['allOf' => [['$ref' => '#/components/schemas/Base'], ['type' => 'object', 'properties' => ['age' => ['type' => 'integer']]]]],
            'Base' => ['type' => 'object', 'properties' => ['parent' => ['anyOf' => [['$ref' => '#/components/schemas/Root'], ['type' => 'null']]]]]],
        ['age' => 1, 'parent' => ['age' => 2, 'parent' => null]],
        ['age' => 1, 'parent' => ['age' => 2, 'parent' => null, 'extra' => true]],
    ],
]);

it('nezmění komponentu se jménem kolidujícím s kopií rekurze', function () {
    $document = json_decode(file_get_contents($this->kontrakt), true, flags: JSON_THROW_ON_ERROR);
    $name = '__strict_'.sha1('closed:#/components/schemas/Node');
    $document['components']['schemas'][$name] = ['type' => 'string'];
    file_put_contents($this->kontrakt, json_encode($document, JSON_THROW_ON_ERROR));
    $valid = ['name' => 'root', 'children' => [['name' => 'child', 'children' => []]]];
    Kontrakt::odpovida(ContractFixture::response($valid), 'GET', '/tree', $this->kontrakt);
    $valid['children'][0]['extra'] = true;
    expect(fn () => Kontrakt::odpovida(ContractFixture::response($valid), 'GET', '/tree', $this->kontrakt))
        ->toThrow(AssertionFailedError::class, 'neodpovídá kontraktu');
});
