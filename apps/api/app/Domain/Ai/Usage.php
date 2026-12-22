<?php

namespace App\Domain\Ai;

/**
 * Spotřeba tokenů jednoho volání. Tokeny z cache jsou mimo `inputTokens`, přemýšlení je ve
 * `outputTokens`; překladač převede sémantiku poskytovatele (OpenAI počítá cache do vstupních).
 *
 * Zápis do cache je rozdělený podle životnosti ({@see CacheLifetime}): krátká a dlouhá cache se
 * platí jinou cenou (#135). Součet obou je zápis do cache celkem. Na kolonky providera je
 * převede jeho překladač; provider s jedinou sazbou zápisu plní krátkou (#754).
 */
final readonly class Usage
{
    public function __construct(
        public int $inputTokens = 0,
        public int $outputTokens = 0,
        public int $cacheReadTokens = 0,
        public int $cacheWriteShortTokens = 0,
        public int $cacheWriteLongTokens = 0,
    ) {}

    /**
     * Součet se spotřebou jiného pokusu téhož volání (přerušený stream, který se zopakoval).
     */
    public function plus(self $other): self
    {
        return new self(
            $this->inputTokens + $other->inputTokens,
            $this->outputTokens + $other->outputTokens,
            $this->cacheReadTokens + $other->cacheReadTokens,
            $this->cacheWriteShortTokens + $other->cacheWriteShortTokens,
            $this->cacheWriteLongTokens + $other->cacheWriteLongTokens,
        );
    }
}
