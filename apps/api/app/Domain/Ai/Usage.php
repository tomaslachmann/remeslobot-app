<?php

namespace App\Domain\Ai;

/**
 * Spotřeba tokenů jednoho volání. Tokeny z cache jsou mimo `inputTokens`, přemýšlení je ve
 * `outputTokens`; překladač převede sémantiku poskytovatele (OpenAI počítá cache do vstupních).
 *
 * Zápis do cache je rozdělený podle životnosti: krátká a hodinová cache se platí jinou cenou
 * a API je vykazuje zvlášť (#135). Součet obou je zápis do cache celkem.
 */
final readonly class Usage
{
    public function __construct(
        public int $inputTokens = 0,
        public int $outputTokens = 0,
        public int $cacheReadTokens = 0,
        public int $cacheWrite5mTokens = 0,
        public int $cacheWrite1hTokens = 0,
    ) {}
}
