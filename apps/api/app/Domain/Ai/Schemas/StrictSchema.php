<?php

namespace App\Domain\Ai\Schemas;

/**
 * Stavitel striktních schémat pro model (strict tool use a structured output): objekt má všechny
 * vlastnosti povinné a žádné další. To je průnik omezení poskytovatelů, proto ho staví jedno
 * místo u portu modelu a ne každá doména zvlášť (krystalizace, bloky rozhovoru, nástroje tahu).
 */
final class StrictSchema
{
    /** Příznaky, se kterými se schéma pro model převádí na JSON. */
    public const int JSON_FLAGS = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;

    /**
     * Objekt s vlastnostmi `$properties` v daném pořadí, všechny povinné, nic navíc. Vlastnost
     * smí být i vnořený objekt z tohoto stavitele.
     *
     * @param  array<string, mixed>  $properties  schéma každé vlastnosti
     * @return array{type: 'object', properties: array<string, mixed>, required: list<string>, additionalProperties: false}
     */
    public static function object(array $properties): array
    {
        return [
            'type' => 'object',
            'properties' => $properties,
            'required' => array_keys($properties),
            'additionalProperties' => false,
        ];
    }

    /**
     * Totéž jako JSON pro moduly, které schémata skládají jako text: vlastnosti jsou schémata
     * v JSON a do výsledku se vloží beze změny tvaru.
     *
     * @param  array<string, string>  $properties  schéma každé vlastnosti v JSON
     */
    public static function objectJson(array $properties): string
    {
        return json_encode(self::object(array_map(fn (string $schema) => json_decode($schema, flags: JSON_THROW_ON_ERROR), $properties)), self::JSON_FLAGS);
    }
}
