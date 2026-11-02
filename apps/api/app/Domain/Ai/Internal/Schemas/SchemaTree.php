<?php

namespace App\Domain\Ai\Internal\Schemas;

use stdClass;

/**
 * Všechna podschémata jednoho JSON Schema (draft 2020-12) s cestou jako JSON pointer, kořen
 * včetně (cesta `''`). Společná procházka pro počítání rozpočtu ({@see SchemaCounts}) i pro
 * kompilaci schématu ({@see JsonSchema::compile()}); `$ref` se nesleduje.
 */
final class SchemaTree
{
    /** Kde ve schématu leží další schémata: jedno, seznam, nebo mapa jméno => schéma. */
    private const array SINGLE = ['items', 'additionalItems', 'additionalProperties', 'unevaluatedItems', 'unevaluatedProperties', 'contains', 'propertyNames', 'not', 'if', 'then', 'else', 'contentSchema'];

    private const array LISTS = ['anyOf', 'oneOf', 'allOf', 'prefixItems'];

    private const array MAPS = ['properties', 'patternProperties', 'dependentSchemas', '$defs', 'definitions'];

    /**
     * @return array<string, stdClass> JSON pointer => podschéma
     */
    public static function nodes(stdClass $schema, string $pointer = ''): array
    {
        $nodes = [$pointer => $schema];

        foreach (self::children($schema) as $path => $child) {
            $nodes += self::nodes($child, "{$pointer}/{$path}");
        }

        return $nodes;
    }

    /**
     * Přímá podschémata s relativní cestou (segmenty escapované podle RFC 6901).
     *
     * @return array<string, stdClass>
     */
    private static function children(stdClass $schema): array
    {
        $children = [];

        foreach (self::SINGLE as $key) {
            $children[self::segment($key)] = $schema->{$key} ?? null;
        }

        foreach (self::LISTS as $key) {
            foreach (is_array($schema->{$key} ?? null) ? $schema->{$key} : [] as $index => $child) {
                $children[self::segment($key)."/{$index}"] = $child;
            }
        }

        foreach (self::MAPS as $key) {
            foreach (($schema->{$key} ?? null) instanceof stdClass ? get_object_vars($schema->{$key}) : [] as $name => $child) {
                $children[self::segment($key).'/'.self::segment((string) $name)] = $child;
            }
        }

        return array_filter($children, fn (mixed $child) => $child instanceof stdClass);
    }

    private static function segment(string $key): string
    {
        return strtr($key, ['~' => '~0', '/' => '~1']);
    }
}
