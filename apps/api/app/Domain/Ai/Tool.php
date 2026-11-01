<?php

namespace App\Domain\Ai;

/**
 * Nástroj, který model smí navrhnout zavolat.
 */
final readonly class Tool
{
    /**
     * @param  array<string, mixed>  $inputSchema  JSON Schema vstupu
     */
    public function __construct(
        public string $name,
        public string $description,
        public array $inputSchema,
    ) {}

    /**
     * @return array{name: string, description: string, input_schema: array<string, mixed>}
     */
    public function toArray(): array
    {
        return ['name' => $this->name, 'description' => $this->description, 'input_schema' => $this->inputSchema];
    }
}
