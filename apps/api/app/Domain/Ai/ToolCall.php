<?php

namespace App\Domain\Ai;

/**
 * Model chce zavolat nástroj. Neprovede se, dokud ho volající neověří a nespustí.
 */
final readonly class ToolCall
{
    /**
     * @param  array<string, mixed>  $input
     */
    public function __construct(
        public string $id,
        public string $name,
        public array $input,
    ) {}

    /**
     * @return array{type: 'tool_use', id: string, name: string, input: array<string, mixed>}
     */
    public function toArray(): array
    {
        return ['type' => 'tool_use', 'id' => $this->id, 'name' => $this->name, 'input' => $this->input];
    }
}
