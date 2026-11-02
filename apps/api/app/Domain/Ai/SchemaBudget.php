<?php

namespace App\Domain\Ai;

use App\Domain\Ai\Internal\JsonObject;
use stdClass;

/**
 * Rozpočet strict schémat jednoho requestu (H5, návrh §1.7) v průniku poskytovatelů. Anthropic
 * dovolí v requestu nejvýš 20 strict nástrojů, 24 volitelných a 16 union parametrů napříč strict
 * schématy; OpenAI strict chce všechny vlastnosti v `required` a volitelnost jen jako union s `null`.
 * V průniku tedy žádný volitelný parametr, nullable pole je union a zbytek limitu je rezerva.
 *
 * Počítají se strict nástroje a schéma odpovědi; nestrict nástroje do rozpočtu nepatří. Parametr
 * je každá vlastnost objektu v celém stromu schématu (i uvnitř `items`, `anyOf` a `$defs`).
 */
final readonly class SchemaBudget
{
    public const int MAX_STRICT_TOOLS = 12;

    public const int MAX_OPTIONAL_PARAMETERS = 0;

    public const int MAX_UNION_PARAMETERS = 10;

    /** Kde ve schématu leží další schémata (jedno, seznam, nebo mapa jméno => schéma). */
    private const array SINGLE = ['items', 'additionalItems', 'not'];

    private const array LISTS = ['anyOf', 'oneOf', 'allOf', 'prefixItems'];

    private const array MAPS = ['properties', '$defs', 'definitions'];

    private function __construct(
        public int $strictTools,
        public int $optionalParameters,
        public int $unionParameters,
    ) {}

    /**
     * @param  list<Tool>  $tools
     */
    public static function of(array $tools, ?OutputSchema $outputSchema = null): self
    {
        $strict = array_values(array_filter($tools, fn (Tool $tool) => $tool->strict));
        $schemas = array_map(fn (Tool $tool) => JsonObject::decode($tool->parametersSchema, 'Schéma parametrů nástroje'), $strict);

        if ($outputSchema !== null) {
            $schemas[] = JsonObject::decode($outputSchema->schema, 'Schéma odpovědi');
        }

        $optional = 0;
        $unions = 0;

        foreach ($schemas as $schema) {
            self::walk($schema, $optional, $unions, root: true);
        }

        return new self(count($strict), $optional, $unions);
    }

    /**
     * Co rozpočet překračuje; prázdný seznam = request se vejde.
     *
     * @return list<string>
     */
    public function violations(): array
    {
        $limits = [
            'strict nástrojů' => [$this->strictTools, self::MAX_STRICT_TOOLS],
            'volitelných parametrů' => [$this->optionalParameters, self::MAX_OPTIONAL_PARAMETERS],
            'union parametrů (nullable pole včetně)' => [$this->unionParameters, self::MAX_UNION_PARAMETERS],
        ];
        $violations = [];

        foreach ($limits as $what => [$count, $max]) {
            if ($count > $max) {
                $violations[] = "{$count} {$what}, nejvýš {$max}";
            }
        }

        return $violations;
    }

    private static function walk(stdClass $schema, int &$optional, int &$unions, bool $root = false): void
    {
        $type = $schema->type ?? null;

        if (! $root && (isset($schema->anyOf) || isset($schema->oneOf) || (is_array($type) && count($type) > 1))) {
            $unions++;
        }

        if (($schema->properties ?? null) instanceof stdClass) {
            $required = array_filter(is_array($schema->required ?? null) ? $schema->required : [], is_string(...));
            $optional += count(array_diff(array_keys(get_object_vars($schema->properties)), $required));
        }

        foreach (self::children($schema) as $child) {
            self::walk($child, $optional, $unions);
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
