<?php

namespace App\Http\OpenApi\Json;

use Dedoc\Scramble\Support\Generator\Types\Type;
use JsonException;

/**
 * Schéma, které už existuje jako JSON Schema (sloty bloku z modulu druhu), vložené do kontraktu
 * beze změny. Kontrakt tak popisuje přesně totéž, co API při zápisu ověřuje, a nevzniká druhý
 * přepis téhož tvaru.
 */
final class RawSchema extends Type
{
    /** @var array<string, mixed> */
    private readonly array $schema;

    /** @throws JsonException */
    public function __construct(string $json)
    {
        parent::__construct('raw');
        // Vnořené objekty zůstanou objekty (prázdné `{}` se nesmí stát seznamem `[]`).
        /** @var array<string, mixed> $schema */
        $schema = (array) json_decode($json, false, flags: JSON_THROW_ON_ERROR);
        $this->schema = $schema;
    }

    public function serializeAs31(): mixed
    {
        return $this->schema;
    }

    public function serializeAs32(): mixed
    {
        return $this->schema;
    }
}
