<?php

namespace App\Domain\Ai;

/**
 * Výsledek nástroje, který volající vrací modelu.
 */
final readonly class ToolResult
{
    public function __construct(
        public string $toolCallId,
        public string $content,
        public bool $isError = false,
    ) {}

    /**
     * @return array{type: 'tool_result', tool_use_id: string, content: string, is_error: bool}
     */
    public function toArray(): array
    {
        return ['type' => 'tool_result', 'tool_use_id' => $this->toolCallId, 'content' => $this->content, 'is_error' => $this->isError];
    }
}
