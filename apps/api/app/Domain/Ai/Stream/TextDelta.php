<?php

namespace App\Domain\Ai\Stream;

/**
 * Další kousek textu odpovědi.
 */
final readonly class TextDelta implements Event
{
    public function __construct(public string $text) {}

    public function payload(): array
    {
        return ['type' => 'text_delta', 'text' => $this->text];
    }
}
