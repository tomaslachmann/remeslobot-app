<?php

namespace App\Domain\Ai;

/**
 * Spotřeba tokenů jednoho volání. Tokeny z cache jsou mimo `inputTokens`.
 */
final readonly class Usage
{
    public function __construct(
        public int $inputTokens = 0,
        public int $outputTokens = 0,
        public int $cacheReadTokens = 0,
        public int $cacheWriteTokens = 0,
    ) {}
}
