<?php

namespace App\Domain\Ai;

use App\Domain\Ai\Internal\JsonObject;
use App\Domain\Ai\Internal\Schemas\SchemaCounts;

/**
 * Rozpočet strict schémat jednoho requestu (H5, návrh §1.7) v průniku poskytovatelů. Anthropic
 * dovolí v requestu nejvýš 20 strict nástrojů, 24 volitelných a 16 union parametrů napříč strict
 * schématy; OpenAI strict chce všechny vlastnosti v `required` a volitelnost jen jako union s `null`.
 * V průniku tedy žádný volitelný parametr, nullable pole je union a zbytek limitu je rezerva.
 *
 * Počítají se strict nástroje a schéma odpovědi; nestrict nástroje do rozpočtu nepatří. Jak se
 * parametry počítají, říká {@see SchemaCounts}.
 */
final readonly class SchemaBudget
{
    public const int MAX_STRICT_TOOLS = 12;

    public const int MAX_OPTIONAL_PARAMETERS = 0;

    public const int MAX_UNION_PARAMETERS = 10;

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
        $strict = Tool::onlyStrict($tools);
        $schemas = array_map(fn (Tool $tool) => JsonObject::decode($tool->parametersSchema, 'Schéma parametrů nástroje'), $strict);

        if ($outputSchema !== null) {
            $schemas[] = JsonObject::decode($outputSchema->schema, 'Schéma odpovědi');
        }

        $optional = 0;
        $unions = 0;

        foreach ($schemas as $schema) {
            $counts = SchemaCounts::of($schema);
            $optional += $counts['optional'];
            $unions += $counts['unions'];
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
}
