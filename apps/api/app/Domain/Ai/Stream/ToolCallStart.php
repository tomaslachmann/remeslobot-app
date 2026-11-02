<?php

namespace App\Domain\Ai\Stream;

/**
 * Model začal volání nástroje. `$index` páruje začátek s kousky vstupu a koncem (pořadí bloku
 * ve streamu poskytovatele); id volání přijde jen tady.
 */
final readonly class ToolCallStart implements Event
{
    public function __construct(
        public string $toolCallId,
        public int $index,
        public string $name,
    ) {}

    public function payload(): array
    {
        return ['type' => 'tool_call_start', 'tool_call_id' => $this->toolCallId, 'index' => $this->index, 'name' => $this->name];
    }
}
