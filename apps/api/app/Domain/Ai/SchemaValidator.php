<?php

namespace App\Domain\Ai;

use App\Domain\Ai\Internal\Schemas\JsonSchema;
use InvalidArgumentException;

/**
 * Kontrola JSON proti schématu stejným kódem, jakým port ověřuje odpověď modelu. Pro vstup
 * nestrict nástrojů: kdo nástroj provádí, ho ověří a porušení vrátí modelu jako chybu nástroje.
 */
final class SchemaValidator
{
    /**
     * @param  string  $schema  JSON Schema (např. {@see Tool::$parametersSchema})
     * @param  string  $json  hodnota, např. {@see ToolCall::$inputJson}
     * @return list<string> porušení jako `cesta: důvod`; prázdný seznam = odpovídá
     *
     * @throws InvalidArgumentException když schéma není JSON objekt
     */
    public static function violations(string $schema, string $json): array
    {
        return JsonSchema::violations($schema, $json);
    }
}
