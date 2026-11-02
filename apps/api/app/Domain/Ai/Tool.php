<?php

namespace App\Domain\Ai;

use App\Domain\Ai\Internal\JsonObject;
use JsonSerializable;
use stdClass;

/**
 * Nástroj, který model smí navrhnout zavolat. Schéma vstupu drží jako surový JSON a poskytovateli
 * ho pošle beze změny: prázdný objekt (`"properties": {}`) by se z pole poslal jako `[]`.
 */
final readonly class Tool implements JsonSerializable
{
    /**
     * @param  string  $inputSchema  JSON Schema vstupu (JSON objekt s `"type": "object"`)
     */
    public function __construct(
        public string $name,
        public string $description,
        public string $inputSchema,
    ) {
        JsonObject::decode($inputSchema, 'Schéma vstupu nástroje');
    }

    /**
     * Tvar API poskytovatele, pro záznam volání i k odeslání.
     *
     * @return array{name: string, description: string, input_schema: stdClass}
     */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'description' => $this->description,
            'input_schema' => JsonObject::decode($this->inputSchema, 'Schéma vstupu nástroje'),
        ];
    }

    /**
     * @return array{name: string, description: string, input_schema: stdClass}
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
