<?php

namespace App\Domain\Ai;

use App\Domain\Ai\Internal\JsonObject;

/**
 * Nástroj, který model smí navrhnout zavolat. Schéma parametrů drží jako surový JSON a překladač
 * ho pošle beze změny: prázdný objekt (`"properties": {}`) by se z pole poslal jako `[]`.
 *
 * Strict nástroj poskytovatel volá jen se vstupem podle schématu (u OpenAI za cenu vypnutých
 * paralelních volání) a port vstup přesto ověří lokálně. Strict jsou jen nástroje, kde na vstupu
 * závisí peníze nebo odeslání; jejich schémata hlídá {@see SchemaBudget}.
 */
final readonly class Tool
{
    /**
     * @param  string  $parametersSchema  JSON Schema parametrů (JSON objekt s `"type": "object"`)
     */
    public function __construct(
        public string $name,
        public string $description,
        public string $parametersSchema,
        public bool $strict = false,
    ) {
        JsonObject::decode($parametersSchema, 'Schéma parametrů nástroje');
    }

    /**
     * Jen strict nástroje, v původním pořadí.
     *
     * @param  list<Tool>  $tools
     * @return list<Tool>
     */
    public static function onlyStrict(array $tools): array
    {
        return array_values(array_filter($tools, fn (Tool $tool) => $tool->strict));
    }
}
