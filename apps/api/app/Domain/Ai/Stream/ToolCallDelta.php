<?php

namespace App\Domain\Ai\Stream;

/**
 * Další kousek vstupu volání nástroje: část JSON, celý platí až po {@see ToolCallEnd}.
 */
final readonly class ToolCallDelta implements Event
{
    public function __construct(
        public int $index,
        public string $partialJson,
    ) {}

    public function payload(): array
    {
        return ['type' => 'tool_call_delta', 'index' => $this->index, 'partial_json' => $this->partialJson];
    }
}
