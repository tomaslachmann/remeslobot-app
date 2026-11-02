<?php

namespace App\Domain\Files\Scanning;

/** Výsledek kontroly: čistý obsah, nebo nalezený virus s názvem signatury. */
final readonly class ScanVerdict
{
    private function __construct(public bool $clean, public ?string $signature) {}

    public static function clean(): self
    {
        return new self(true, null);
    }

    public static function infected(string $signature): self
    {
        return new self(false, $signature);
    }
}
