<?php

namespace App\Domain\Ai;

final readonly class Text
{
    public function __construct(public string $text) {}

    /**
     * @return array{type: 'text', text: string}
     */
    public function toArray(): array
    {
        return ['type' => 'text', 'text' => $this->text];
    }
}
