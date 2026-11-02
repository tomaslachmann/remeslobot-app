<?php

namespace App\Domain\Ai\Stream;

/**
 * Volání nástroje je celé.
 */
final readonly class ToolCallEnd implements Event
{
    public function __construct(public int $index) {}

    public function payload(): array
    {
        return ['type' => 'tool_call_end', 'index' => $this->index];
    }
}
