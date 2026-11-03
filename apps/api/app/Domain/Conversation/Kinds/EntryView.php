<?php

namespace App\Domain\Conversation\Kinds;

/**
 * Obsah záznamu, jak ho ukáže aplikace: text, nebo druh bloku. Odkazy na návrh a krok jsou
 * na záznamu samém, pro všechny druhy stejně.
 */
final readonly class EntryView
{
    public function __construct(
        public ?string $text = null,
        public ?string $blockType = null,
    ) {}
}
