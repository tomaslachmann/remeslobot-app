<?php

namespace App\Domain\Ai\Stream;

/**
 * Volání selhalo (poskytovatel, síť, nebo se v tahu nepovedl záznam volání). Co už přišlo,
 * neplatí.
 */
final readonly class Failed implements Event
{
    public function __construct(public string $message) {}

    public function payload(): array
    {
        return ['type' => 'error', 'message' => $this->message];
    }
}
