<?php

namespace App\Domain\Ai;

/**
 * Blok odpovědi, kterému doména nerozumí (např. přemýšlení modelu). Při dalším volání
 * se musí poslat zpátky přesně tak, jak přišel, jinak ho poskytovatel odmítne.
 */
final readonly class OpaqueBlock
{
    /**
     * @param  array<string, mixed>  $block  blok ve tvaru API poskytovatele
     */
    public function __construct(public array $block) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return $this->block;
    }
}
