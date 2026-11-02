<?php

namespace App\Domain\Ai;

/**
 * Spotřeba tokenů jednoho volání. Tokeny z cache jsou mimo `inputTokens`, přemýšlení je ve
 * `outputTokens`; překladač převede sémantiku poskytovatele (OpenAI počítá cache do vstupních).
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
