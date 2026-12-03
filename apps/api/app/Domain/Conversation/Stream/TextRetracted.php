<?php

namespace App\Domain\Conversation\Stream;

use App\Domain\Ai\Stream\Event;

/**
 * Jádro vrátilo modelu odpověď, jejíž text už odtekl proudem (`text_delta`): aplikace ho má stáhnout (#1727).
 * Model tenhle druh nezná, posílá ho jádro tahu, proto ve slovníku událostí modelu není, jen ve zprávách
 * streamu rozhovoru (`packages/contracts/events/conversation.json`). Nese jen druh: stahuje se všechen text
 * tahu, který aplikace dosud ukazovala jako odpověď.
 */
final readonly class TextRetracted implements Event
{
    public function payload(): array
    {
        return ['type' => 'text_retracted'];
    }
}
