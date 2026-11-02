<?php

namespace App\Domain\Ai;

use App\Domain\Ai\Internal\JsonFields;
use stdClass;

final readonly class Text implements Block
{
    public function __construct(public string $text) {}

    public static function kind(): string
    {
        return 'text';
    }

    public function toCanonical(): array
    {
        return ['text' => $this->text];
    }

    public static function fromCanonical(stdClass $block): static
    {
        return new self(JsonFields::string($block, 'text'));
    }
}
