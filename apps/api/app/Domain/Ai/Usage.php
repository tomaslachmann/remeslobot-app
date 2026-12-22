<?php

namespace App\Domain\Ai;

/**
 * Spotřeba tokenů jednoho volání. Tokeny z cache jsou mimo `inputTokens`, přemýšlení je ve
 * `outputTokens`; překladač převede sémantiku poskytovatele (OpenAI počítá cache do vstupních).
 *
 * Zápis do cache je rozdělený podle životnosti ({@see CacheLifetime}): krátká a dlouhá cache se
 * platí jinou cenou (#135). Součet obou je zápis do cache celkem. Na kolonky providera je
 * převede jeho překladač; provider s jedinou sazbou zápisu plní krátkou (#754).
 *
 * Volání, jehož přerušený stream se zopakoval, má v kolonkách součet všech pokusů a drží i spotřebu každého
 * z nich ({@see attempts()}): sazba za dlouhý prompt se řídí velikostí jednoho requestu, ne součtem.
 */
final readonly class Usage
{
    /**
     * @param  list<self>  $attempts  spotřeba jednotlivých pokusů, plní jen {@see plus()}
     */
    public function __construct(
        public int $inputTokens = 0,
        public int $outputTokens = 0,
        public int $cacheReadTokens = 0,
        public int $cacheWriteShortTokens = 0,
        public int $cacheWriteLongTokens = 0,
        private array $attempts = [],
    ) {}

    /**
     * Spotřeba jednotlivých requestů volání; bez opakování jen ona sama.
     *
     * @return non-empty-list<self>
     */
    public function attempts(): array
    {
        return $this->attempts === [] ? [$this] : $this->attempts;
    }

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
            [...$this->attempts(), ...$other->attempts()],
        );
    }
}
