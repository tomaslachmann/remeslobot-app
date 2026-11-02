<?php

namespace App\Domain\Ai\Internal\Schemas;

use stdClass;

/**
 * Volitelné a union parametry v celém stromu jednoho JSON Schema (i uvnitř `items`, `anyOf`
 * a `$defs`). Union je schéma s `anyOf`/`oneOf` nebo s `type` jako polem více typů (nullable pole
 * včetně), kdekoli kromě kořene; volitelný je parametr mimo `required` v kterémkoli objektu.
 * Definice v `$defs` se počítá jednou, `$ref` se nesleduje.
 */
final class SchemaCounts
{
    /** Kde ve schématu leží další schémata (jedno, seznam, nebo mapa jméno => schéma). */
    private const array SINGLE = ['items', 'additionalItems', 'not'];

    private const array LISTS = ['anyOf', 'oneOf', 'allOf', 'prefixItems'];

    private const array MAPS = ['properties', '$defs', 'definitions'];

    /**
     * @return array{optional: int, unions: int}
     */
    public static function of(stdClass $schema): array
    {
        $counts = ['optional' => 0, 'unions' => 0];
        self::walk($schema, $counts, root: true);

        return $counts;
    }

    /**
     * @param  array{optional: int, unions: int}  $counts
     */
    private static function walk(stdClass $schema, array &$counts, bool $root = false): void
    {
        $type = $schema->type ?? null;

        if (! $root && (isset($schema->anyOf) || isset($schema->oneOf) || (is_array($type) && count($type) > 1))) {
            $counts['unions']++;
        }

        if (($schema->properties ?? null) instanceof stdClass) {
            $required = array_filter(is_array($schema->required ?? null) ? $schema->required : [], is_string(...));
            $counts['optional'] += count(array_diff(array_keys(get_object_vars($schema->properties)), $required));
        }

        foreach (self::children($schema) as $child) {
            self::walk($child, $counts);
        }
    }

    /**
     * @return list<stdClass>
     */
    private static function children(stdClass $schema): array
    {
        $children = [];

        foreach (self::SINGLE as $key) {
            $children[] = $schema->{$key} ?? null;
        }

        foreach (self::LISTS as $key) {
            array_push($children, ...(is_array($schema->{$key} ?? null) ? $schema->{$key} : []));
        }

        foreach (self::MAPS as $key) {
            array_push($children, ...array_values(($schema->{$key} ?? null) instanceof stdClass ? get_object_vars($schema->{$key}) : []));
        }

        return array_values(array_filter($children, fn (mixed $child) => $child instanceof stdClass));
    }
}
