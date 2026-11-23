<?php

namespace App\Domain\Rooms\Outbound\Origins\Handoff;

use App\Domain\Rooms\Outbound\Origins\MessageOrigin;
use App\Domain\Rooms\Outbound\Origins\Reply\ReplyOrigin;

/**
 * Šablona předání jako odpověď tahu („Tohle vám řekne řemeslník sám, napíšu mu to.“): odejde
 * hned jako odpověď ({@see ReplyOrigin}), tiché hodiny, strop ani přeověření ji nedrží. Odpovědí
 * ale není: zákazník pořád čeká, takže jeho otázka po přiřazení místnosti zůstane bez odpovědi
 * (zakladatel 5. 11. 2026 k #529: „Nepočítá se (Recommended)“).
 */
final readonly class HandoffOrigin implements MessageOrigin
{
    public function name(): string
    {
        return 'handoff';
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

    /** Zákazník se zákazem nedostane ani šablonu předání (#1038, výjimka z invariantu §1.3). */
    public function stoppedByContactRefusal(): bool
    {
        return true;
    }

    /** Předání řemeslníkovi odpovídá na rozhovor zákazníka, nezahajuje ho. */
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
        return false;
    }

    public function writtenByTradesman(): bool
    {
        return false;
    }
}
