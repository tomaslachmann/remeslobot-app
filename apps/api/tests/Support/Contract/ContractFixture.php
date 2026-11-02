<?php

namespace Tests\Support\Contract;

use Illuminate\Http\JsonResponse;
use Illuminate\Testing\TestResponse;

final class ContractFixture
{
    /**
     * Kontrakt sestavený jen pro test, ve tvaru, jaký píše Scramble
     * (odpovědi 404 a 422 přes `$ref`, 204 bez těla).
     */
    public static function create(): string
    {
        $schemaOdpovedi = fn (array $schema) => ['description' => '', 'content' => ['application/json' => ['schema' => $schema]]];
        $zakazka = ['$ref' => '#/components/schemas/Zakazka'];

        $soubor = tempnam(sys_get_temp_dir(), 'kontrakt');
        file_put_contents($soubor, json_encode([
            'openapi' => '3.1.0',
            'info' => ['title' => 'Test', 'version' => '0'],
            'paths' => [
                '/tree' => ['get' => ['responses' => ['200' => $schemaOdpovedi(['$ref' => '#/components/schemas/Node'])]]],
                '/tree-composed' => ['get' => ['responses' => ['200' => $schemaOdpovedi(['$ref' => '#/components/schemas/TreeComposed'])]]],
                '/mutual' => ['get' => ['responses' => ['200' => $schemaOdpovedi(['$ref' => '#/components/schemas/First'])]]],
                '/free' => ['get' => ['responses' => ['200' => $schemaOdpovedi(['type' => 'object'])]]],
                '/free-ref' => ['get' => ['responses' => ['200' => $schemaOdpovedi(['$ref' => '#/components/schemas/Free'])]]],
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
                    'Free' => ['type' => 'object'],
                    'TreeBase' => ['type' => 'object', 'properties' => ['name' => ['type' => 'string']], 'required' => ['name']],
                    'TreeComposed' => ['allOf' => [
                        ['$ref' => '#/components/schemas/TreeBase'],
                        ['type' => 'object', 'properties' => ['children' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/TreeComposed']]], 'required' => ['children']],
                    ]],
                    'First' => ['type' => 'object', 'properties' => ['second' => ['$ref' => '#/components/schemas/Second']]],
                    'Second' => ['type' => 'object', 'properties' => ['first' => ['$ref' => '#/components/schemas/First']]],
                    'Node' => ['type' => 'object', 'properties' => [
                        'name' => ['type' => 'string'],
                        'children' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Node']],
                    ], 'required' => ['name', 'children']],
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
     * @return TestResponse<JsonResponse>
     */
    public static function response(mixed $telo, int $status = 200): TestResponse
    {
        return TestResponse::fromBaseResponse(response()->json($telo, $status));
    }
}
