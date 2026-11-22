<?php

namespace App\Domain\Ai\Internal\Schemas;

use App\Domain\Ai\SchemaBudget;
use stdClass;

/**
 * Volitelné a union parametry v celém stromu jednoho JSON Schema ({@see SchemaTree}: i uvnitř
 * `items`, `anyOf` a `$defs`). Union je schéma s `anyOf`/`oneOf` nebo s `type` jako polem více
 * typů (nullable pole včetně), kdekoli kromě kořene; volitelný je parametr mimo `required`
 * v kterémkoli objektu. Definice v `$defs` se počítá jednou, `$ref` se nesleduje. Velikost (`size`) je počet
 * podschémat a hodnot výčtů ({@see SchemaBudget::MAX_SCHEMA_SIZE}): popisy ani délka textů se nepočítají.
 */
final class SchemaCounts
{
    /**
     * @return array{optional: int, unions: int, size: int}
     */
    public static function of(stdClass $schema): array
    {
        $counts = ['optional' => 0, 'unions' => 0, 'size' => 0];

        foreach (SchemaTree::nodes($schema) as $pointer => $node) {
            self::count($node, $counts, root: $pointer === '');
        }

        return $counts;
    }

    /**
     * @param  array{optional: int, unions: int, size: int}  $counts
     */
    private static function count(stdClass $schema, array &$counts, bool $root): void
    {
        $type = $schema->type ?? null;
        $counts['size'] += 1 + (is_array($schema->enum ?? null) ? count($schema->enum) : 0);

        if (! $root && (isset($schema->anyOf) || isset($schema->oneOf) || (is_array($type) && count($type) > 1))) {
            $counts['unions']++;
        }

        if (($schema->properties ?? null) instanceof stdClass) {
            $required = array_filter(is_array($schema->required ?? null) ? $schema->required : [], is_string(...));
            $counts['optional'] += count(array_diff(array_keys(get_object_vars($schema->properties)), $required));
        }
    }
}
