<?php

namespace App\Domain\Conversation\Kinds;

use App\Domain\Conversation\Blocks\Block;

/**
 * Obsah záznamu, jak ho ukáže aplikace: text, nebo blok (druh a sloty), u odpovědi parťáka a jeho
 * posledního bloku i s přemýšlením. Odkazy na návrh a krok jsou na záznamu samém, pro všechny druhy
 * stejně; aplikace bere odkaz na návrh jako místo jeho karty v rozhovoru, a kde to neplatí, řekne druh
 * přes `$placesProposal` (#802).
 */
final readonly class EntryView
{
    public function __construct(
        public ?string $text = null,
        public ?Block $block = null,
        public ?EntryThinking $thinking = null,
        public bool $placesProposal = true,
        /** @var list<string>|null rychlé odpovědi uložené u odpovědi parťáka (druh `text_assistant`, #1816) */
        public ?array $quickReplies = null,
    ) {}
}
