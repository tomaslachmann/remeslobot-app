<?php

namespace App\Domain\Crystallization\Discards;

/** Položka okna, kterou stabilizátor zahodil, s důvodem pro zápis do tahu. */
final readonly class DiscardedEntry
{
    public function __construct(public string $slot, public DiscardReason $reason) {}
}
