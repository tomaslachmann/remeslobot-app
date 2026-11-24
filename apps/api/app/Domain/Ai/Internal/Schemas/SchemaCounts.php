<?php

namespace App\Domain\Ai\Internal\Schemas;

use App\Domain\Ai\SchemaBudget;
use stdClass;

/**
 * Volitelné a union parametry v celém stromu jednoho JSON Schema ({@see SchemaTree}: i uvnitř
 * `items`, `anyOf` a `$defs`). Union je schéma s `anyOf`/`oneOf` nebo s `type` jako polem více
 * typů (nullable pole včetně), kdekoli kromě kořene; volitelný je parametr mimo `required`
 * v kterémkoli objektu. Definice v `$defs` se počítá jednou, `$ref` se nesleduje.
 *
 * Velikost (`size`) je odhad velikosti gramatiky, kterou z strict schémat zkompiluje Anthropic
 * ({@see SchemaBudget::MAX_SCHEMA_SIZE}): podschémata, hodnoty výčtů a každý typ navíc v `type` jako poli. Popisy ani
 * délka textů se nepočítají. Odhad je kalibrovaný jen na dvou bodech (22. 11. 2026: `main` prošel, `main` + jedna
 * větev `anyOf` ne), proto klíčová slova, která gramatiku nafukují a odhad je nezná (`maxLength`, `minLength`,
 * `minItems`, `maxItems`, numerické meze a násobky, `pattern`, `format`), nepočítá: jen hlásí, kolikrát se ve schématu objevila (`unestimated`),
 * a rozpočet je odmítne (review #1389 L4).
 */
final class SchemaCounts
{
    /** Klíčová slova, která gramatiku nafukují a odhad velikosti je nezná. */
    public const array UNESTIMATED = ['maxLength', 'minLength', 'minItems', 'maxItems', 'pattern', 'format', 'minimum', 'maximum', 'exclusiveMinimum', 'exclusiveMaximum', 'multipleOf'];

    /**
     * @return array{optional: int, unions: int, size: int, unestimated: int}
     */
    public static function of(stdClass $schema): array
    {
        $counts = ['optional' => 0, 'unions' => 0, 'size' => 0, 'unestimated' => 0];

        foreach (SchemaTree::nodes($schema) as $pointer => $node) {
            self::count($node, $counts, root: $pointer === '');
        }

        return $counts;
    }

    /**
     * @param  array{optional: int, unions: int, size: int, unestimated: int}  $counts
     */
    private static function count(stdClass $schema, array &$counts, bool $root): void
    {
        $type = $schema->type ?? null;
        $counts['size'] += 1 + (is_array($schema->enum ?? null) ? count($schema->enum) : 0) + (is_array($type) ? max(0, count($type) - 1) : 0);
        $counts['unestimated'] += count(array_intersect(self::UNESTIMATED, array_keys(get_object_vars($schema))));

        if (! $root && (isset($schema->anyOf) || isset($schema->oneOf) || (is_array($type) && count($type) > 1))) {
            $counts['unions']++;
        }

        if (($schema->properties ?? null) instanceof stdClass) {
            $required = array_filter(is_array($schema->required ?? null) ? $schema->required : [], is_string(...));
            $counts['optional'] += count(array_diff(array_keys(get_object_vars($schema->properties)), $required));
        }
    }
}
