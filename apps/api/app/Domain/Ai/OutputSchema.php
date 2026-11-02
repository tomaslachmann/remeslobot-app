<?php

namespace App\Domain\Ai;

use App\Domain\Ai\Internal\JsonObject;
use InvalidArgumentException;

/**
 * Schéma odpovědi: model odpoví jedním JSON objektem podle schématu (structured output).
 * Poskytovatel ho dodržení slibuje, port ho přesto ověří lokálně. Schéma drží jako surový JSON
 * ze stejného důvodu jako {@see Tool}.
 */
final readonly class OutputSchema
{
    /**
     * @param  string  $name  jméno schématu (písmena, číslice, `_` a `-`, nejvýš 64 znaků)
     * @param  string  $schema  JSON Schema odpovědi (JSON objekt s `"type": "object"`)
     */
    public function __construct(
        public string $name,
        public string $schema,
    ) {
        if (preg_match('/^[A-Za-z0-9_-]{1,64}$/', $name) !== 1) {
            throw new InvalidArgumentException("Jméno schématu odpovědi `{$name}` smí mít jen písmena, číslice, `_` a `-` (nejvýš 64 znaků).");
        }

        JsonObject::decode($schema, 'Schéma odpovědi');
    }
}
