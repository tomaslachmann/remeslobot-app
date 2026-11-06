<?php

use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\AssertionFailedError;
use Tests\Support\ApiContract;
use Tests\Support\Contract\ContractFixture;

beforeEach(function () {
    $this->contract = ContractFixture::create();
});

afterEach(function () {
    unlink($this->contract);
});

it('ověří odpověď cesty s parametrem', function () {
    ApiContract::matches(ContractFixture::response(['id' => 1, 'name' => 'Koupelna']), 'GET', '/jobs/{job}', $this->contract);

    expect(fn () => ApiContract::matches(ContractFixture::response(['id' => 'jedna', 'name' => 'Koupelna']), 'GET', '/jobs/{job}', $this->contract))
        ->toThrow(AssertionFailedError::class, 'neodpovídá kontraktu');
});

it('rozbalí odpověď zapsanou přes $ref', function () {
    ApiContract::matches(ContractFixture::response(['message' => 'Neplatná data.', 'errors' => ['name' => ['Povinné.']]], 422), 'GET', '/jobs/{job}', $this->contract);
    ApiContract::matches(ContractFixture::response(['message' => 'Nenalezeno.'], 404), 'GET', '/jobs/{job}', $this->contract);

    expect(fn () => ApiContract::matches(ContractFixture::response(['message' => 'Neplatná data.'], 422), 'GET', '/jobs/{job}', $this->contract))
        ->toThrow(AssertionFailedError::class, 'neodpovídá kontraktu');
});

it('odpověď bez těla v kontraktu ověří jako prázdné tělo', function () {
    ApiContract::matches(TestResponse::fromBaseResponse(response()->noContent()), 'DELETE', '/jobs/{job}', $this->contract);

    expect(fn () => ApiContract::matches(ContractFixture::response(['deleted' => true], 204), 'DELETE', '/jobs/{job}', $this->contract))
        ->toThrow(AssertionFailedError::class, 'nečeká tělo');
});

it('odmítne pole, které kontrakt nezná, i ve sdíleném schématu a v allOf', function () {
    $original = file_get_contents($this->contract);

    expect(fn () => ApiContract::matches(ContractFixture::response(['id' => 1, 'name' => 'Koupelna', 'extra' => 1]), 'GET', '/jobs/{job}', $this->contract))
        ->toThrow(AssertionFailedError::class, 'neodpovídá kontraktu');

    ApiContract::matches(ContractFixture::response([['id' => 1, 'name' => 'Koupelna', 'status' => 'nová']]), 'GET', '/jobs', $this->contract);

    expect(fn () => ApiContract::matches(ContractFixture::response([['id' => 1, 'name' => 'Koupelna', 'status' => 'nová', 'extra' => 1]]), 'GET', '/jobs', $this->contract))
        ->toThrow(AssertionFailedError::class, 'neodpovídá kontraktu')
        ->and(file_get_contents($this->contract))->toBe($original);
});

it('mapa s additionalProperties zůstane otevřená', function () {
    ApiContract::matches(
        ContractFixture::response(['message' => 'Neplatná data.', 'errors' => ['name' => ['Povinné.'], 'price' => ['Číslo.']]], 422),
        'GET', '/jobs/{job}', $this->contract,
    );

    expect(fn () => ApiContract::matches(ContractFixture::response(['message' => 'Neplatná data.', 'errors' => ['name' => ['Povinné.']], 'extra' => 1], 422), 'GET', '/jobs/{job}', $this->contract))
        ->toThrow(AssertionFailedError::class, 'neodpovídá kontraktu');
});

it('chybějící kontrakt ohlásí srozumitelně', function () {
    expect(fn () => ApiContract::matches(ContractFixture::response(['status' => 'ok']), 'GET', '/health', '/neexistuje/openapi.json'))
        ->toThrow(AssertionFailedError::class, 'Kontrakt /neexistuje/openapi.json chybí');
});

it('rekurzivní potomky kontroluje stejně přísně jako kořen', function () {
    $valid = ['name' => 'root', 'children' => [['name' => 'child', 'children' => [['name' => 'leaf', 'children' => []]]]]];
    ApiContract::matches(ContractFixture::response($valid), 'GET', '/tree', $this->contract);
    $valid['children'][0]['children'][0]['extra'] = true;
    expect(fn () => ApiContract::matches(ContractFixture::response($valid), 'GET', '/tree', $this->contract))
        ->toThrow(AssertionFailedError::class, 'neodpovídá kontraktu');
});

it('samotný type object zůstane otevřený', function () {
    ApiContract::matches(ContractFixture::response(['anything' => 123]), 'GET', '/free', $this->contract);
    ApiContract::matches(ContractFixture::response(['anything' => 123]), 'GET', '/free-ref', $this->contract);
});

it('uzavře i vzájemně rekurzivní komponenty', function () {
    $valid = ['second' => ['first' => ['second' => (object) []]]];
    ApiContract::matches(ContractFixture::response($valid), 'GET', '/mutual', $this->contract);
    $valid['second']['first']['extra'] = true;
    expect(fn () => ApiContract::matches(ContractFixture::response($valid), 'GET', '/mutual', $this->contract))
        ->toThrow(AssertionFailedError::class, 'neodpovídá kontraktu');
});

it('rekurzivní skládání zachová pole všech větví a odmítne neznámá', function () {
    $tree = ['name' => 'root', 'children' => [['name' => 'child', 'children' => []]]];
    ApiContract::matches(ContractFixture::response($tree), 'GET', '/tree-composed', $this->contract);
    $tree['children'][0]['extra'] = true;
    expect(fn () => ApiContract::matches(ContractFixture::response($tree), 'GET', '/tree-composed', $this->contract))
        ->toThrow(AssertionFailedError::class, 'neodpovídá kontraktu');
});

it('uzavírá cyklické odkazy ve skládání i přes alias', function (array $schemas, array $valid, array $invalid) {
    $document = json_decode(file_get_contents($this->contract), true, flags: JSON_THROW_ON_ERROR);
    $document['components']['schemas'] = [...$document['components']['schemas'], ...$schemas];
    $document['paths']['/recursive'] = ['get' => ['responses' => ['200' => [
        'description' => '', 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Root']]],
    ]]]];
    file_put_contents($this->contract, json_encode($document, JSON_THROW_ON_ERROR));
    ApiContract::matches(ContractFixture::response($valid), 'GET', '/recursive', $this->contract);
    expect(fn () => ApiContract::matches(ContractFixture::response($invalid), 'GET', '/recursive', $this->contract))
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
    $document = json_decode(file_get_contents($this->contract), true, flags: JSON_THROW_ON_ERROR);
    $name = '__strict_'.sha1('closed:#/components/schemas/Node');
    $document['components']['schemas'][$name] = ['type' => 'string'];
    file_put_contents($this->contract, json_encode($document, JSON_THROW_ON_ERROR));
    $valid = ['name' => 'root', 'children' => [['name' => 'child', 'children' => []]]];
    ApiContract::matches(ContractFixture::response($valid), 'GET', '/tree', $this->contract);
    $valid['children'][0]['extra'] = true;
    expect(fn () => ApiContract::matches(ContractFixture::response($valid), 'GET', '/tree', $this->contract))
        ->toThrow(AssertionFailedError::class, 'neodpovídá kontraktu');
});
