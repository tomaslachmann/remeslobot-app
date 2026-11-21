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

    /** Zprávu Bára zahajuje sama: zákazníkovi se zákazem ji nepíše. */
    public function stoppedByContactRefusal(): bool
    {
        return true;
    }

    /** Bára se ozývá sama s novým tématem, proto pozdraví. TODO(#1281): až Hlídač bude psát vlastním textem modelu, model sám pozdravit nesmí. */
    public function greets(): bool
    {
        return true;
    }

    /** Připomínka ani urgence na otázku zákazníka neodpovídá. */
    public function answersCustomer(): bool
    {
        return false;
    }

    public function writtenByTradesman(): bool
    {
        return false;
    }
}
