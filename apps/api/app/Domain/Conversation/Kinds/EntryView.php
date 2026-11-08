<?php

namespace App\Domain\Conversation\Kinds;

use App\Domain\Conversation\Blocks\Block;

/**
 * Obsah záznamu, jak ho ukáže aplikace: text, nebo blok (druh a sloty), u odpovědi parťáka a jeho
 * posledního bloku i s přemýšlením. Odkazy na návrh a krok jsou na záznamu samém, pro všechny druhy
 * stejně.
 */
final readonly class EntryView
{
    public function __construct(
        public ?string $text = null,
        public ?Block $block = null,
        public ?EntryThinking $thinking = null,
    ) {}
}
