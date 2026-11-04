<?php

namespace App\Domain\Crystallization\Schemas;

use App\Domain\Ai\OutputSchema;
use App\Domain\Ai\Schemas\StrictSchema;

/**
 * Stavební kameny strict schémat krystalizace v průniku omezení poskytovatelů (návrh §1.7):
 * seznam objektů, text, výčet a odkaz na hodnotu slotu. Objekt (všechny vlastnosti povinné, nic
 * navíc) staví sdílený {@see StrictSchema} u portu modelu.
 */
final class JsonShapes
{
    /** Odkaz na jedinou definici hodnoty slotu ve schématu (jeden union parametr). */
    public const array VALUE = ['$ref' => '#/$defs/value'];

    /**
     * @param  array<string, array<string, mixed>>  $properties
     * @return array<string, mixed>
     */
    public static function listOf(array $properties): array
    {
        return ['type' => 'array', 'items' => StrictSchema::object($properties)];
    }

    /** @return array<string, mixed> */
    public static function text(string $description = ''): array
    {
        return $description === '' ? ['type' => 'string'] : ['type' => 'string', 'description' => $description];
    }

    /**
     * @param  list<string>  $values
     * @return array<string, mixed>
     */
    public static function oneOf(array $values): array
    {
        return ['type' => 'string', 'enum' => $values];
    }

    /** @param  array<string, mixed>  $schema */
    public static function output(string $name, array $schema): OutputSchema
    {
        return new OutputSchema($name, json_encode($schema, StrictSchema::JSON_FLAGS));
    }
}
