<?php

namespace App\Domain\Rooms\Outbound\Origins\ReplyPending;

use App\Domain\Rooms\Outbound\Origins\MessageOrigin;
use App\Domain\Rooms\Outbound\Origins\Reply\ReplyOrigin;

/**
 * Šablona k odpovědi, která čeká na kartě schválení („Ráda to pro vás ověřím a ozvu se vám.“, #630):
 * odejde hned jako odpověď ({@see ReplyOrigin}), tiché hodiny, strop ani přeověření ji nedrží. Odpovědí
 * ale není: zákazník čeká na odpověď z karty, takže jeho otázka po přiřazení místnosti zůstane bez
 * odpovědi (zakladatel 17. 11. 2026 k #529: „Taky nepočítat (Recommended)“). Kryje ji až schválená
 * odpověď z karty s původem `reply`.
 */
final readonly class ReplyPendingOrigin implements MessageOrigin
{
    public function name(): string
    {
        return 'reply_pending';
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

    /** Šablona slibuje, že se Bára ozve; zákazníkovi se zákazem neodejde a odpověď z karty jde s původem `reply` (#1038). */
    public function stoppedByContactRefusal(): bool
    {
        return true;
    }

    /** Odpověď, na kterou zákazník čeká: dohoda drží jen zahajované zprávy. */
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
