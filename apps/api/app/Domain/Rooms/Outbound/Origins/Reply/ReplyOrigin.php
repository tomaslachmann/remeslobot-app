<?php

namespace App\Domain\Rooms\Outbound\Origins\Reply;

use App\Domain\Rooms\Outbound\Origins\MessageOrigin;

/**
 * Odpověď zákazníkovi, který napsal nebo volá první: odejde hned v kterémkoli kanálu a do
 * stropu se nepočítá; odpovědi v rozhovoru strop zpráv nemají (K10).
 */
final readonly class ReplyOrigin implements MessageOrigin
{
    public function name(): string
    {
        return 'reply';
    }

    public function heldByQuietHours(): bool
    {
        return false;
    }

    public function countsTowardLimit(): bool
    {
        return false;
    }

    public function rechecked(): bool
    {
        return false;
    }

    /** Zákazník se zákazem napsal nebo volá sám: Bára mu odpoví (zakladatel 12. 11. 2026: „Bára odpoví, zákaz trvá“). */
    public function stoppedByContactRefusal(): bool
    {
        return false;
    }

    /** Odpověď na to, co zákazník napsal: dohoda drží jen zahajované zprávy. */
    public function stoppedByAgreement(): bool
    {
        return false;
    }

    public function greets(): bool
    {
        return false;
    }

    public function answersCustomer(): bool
    {
        return true;
    }

    public function writtenByTradesman(): bool
    {
        return false;
    }
}
