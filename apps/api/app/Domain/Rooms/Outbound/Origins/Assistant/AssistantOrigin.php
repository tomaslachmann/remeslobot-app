<?php

namespace App\Domain\Rooms\Outbound\Origins\Assistant;

use App\Domain\Rooms\Outbound\Origins\MessageOrigin;

/**
 * Zprávu zahájil parťák sám (Hlídač, urgence, připomínka). Jen ji drží tiché hodiny a pevná
 * zeď, jen ona se počítá do stropu 3 zpráv témuž zákazníkovi za den (K10) a před odesláním
 * se přeověří (rozhodnutí zakladatele 3. 11. 2026, bod 6).
 */
final readonly class AssistantOrigin implements MessageOrigin
{
    public function name(): string
    {
        return 'assistant';
    }

    public function heldByQuietHours(): bool
    {
        return true;
    }

    public function countsTowardLimit(): bool
    {
        return true;
    }

    public function rechecked(): bool
    {
        return true;
    }
}
