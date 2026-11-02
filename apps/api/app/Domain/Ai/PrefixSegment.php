<?php

namespace App\Domain\Ai;

use InvalidArgumentException;

/**
 * Jeden segment stabilního prefixu: text a životnost, po kterou ho má smysl držet v cache.
 * Segment firmy (vrstva 4) je {@see self::long()}, ostatní stačí {@see self::short()}
 * (návrh `system-nad-agentem.md` §1.6).
 */
final readonly class PrefixSegment
{
    /**
     * @throws InvalidArgumentException když je text prázdný nebo jen z bílých znaků
     */
    public function __construct(
        public string $text,
        public CacheLifetime $lifetime = CacheLifetime::Short,
    ) {
        if (trim($text) === '') {
            throw new InvalidArgumentException('Segment stabilního prefixu nesmí být prázdný.');
        }
    }

    public static function short(string $text): self
    {
        return new self($text, CacheLifetime::Short);
    }

    public static function long(string $text): self
    {
        return new self($text, CacheLifetime::Long);
    }
}
