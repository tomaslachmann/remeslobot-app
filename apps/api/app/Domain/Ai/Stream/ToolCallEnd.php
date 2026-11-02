<?php

namespace App\Domain\Ai\Stream;

/**
 * Vstup volání nástroje je celý. Nástroj se tím ještě nesmí provést: smí až po `done`
 * ({@see Done}), protože do té doby může volání selhat (`error`) a odpověď neplatí.
 */
final readonly class ToolCallEnd implements Event
{
    public function __construct(public int $index) {}

    public function payload(): array
    {
        return ['type' => 'tool_call_end', 'index' => $this->index];
    }
}
