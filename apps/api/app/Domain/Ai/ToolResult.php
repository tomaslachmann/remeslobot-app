<?php

namespace App\Domain\Ai;

use App\Domain\Ai\Internal\JsonFields;
use stdClass;

/**
 * Výsledek nástroje, který volající vrací modelu. Páruje se s voláním přes `$toolCallId`.
 */
final readonly class ToolResult implements Block
{
    public function __construct(
        public string $toolCallId,
        public string $content,
        public bool $isError = false,
    ) {}

    public static function kind(): string
    {
        return 'tool_result';
    }

    public function toCanonical(): array
    {
        return ['tool_call_id' => $this->toolCallId, 'content' => $this->content, 'is_error' => $this->isError];
    }

    public static function fromCanonical(stdClass $block): static
    {
        return new self(
            JsonFields::string($block, 'tool_call_id'),
            JsonFields::string($block, 'content'),
            JsonFields::bool($block, 'is_error'),
        );
    }
}
