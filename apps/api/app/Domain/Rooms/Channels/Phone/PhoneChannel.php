<?php

namespace App\Domain\Rooms\Channels\Phone;

use App\Domain\Rooms\Channels\Channel;

/**
 * Telefon: hovor nebo vzkaz z něj (#45); volajícího označí číslo, skryté číslo je neplatné.
 * Sériově karanténou nejde, zdrželo by to odpověď v hovoru (ADR 0041).
 *
 * TODO(#45): obsah vzkazu z hovoru (`take_message`) má jít přes `Quarantine::extract` nad přepisem.
 */
final class PhoneChannel implements Channel
{
    public function name(): string
    {
        return 'phone';
    }

    public function senderIdentifierType(): string
    {
        return 'phone';
    }

    /** Na hovor se odpovídá SMS na číslo volajícího (ADR 0036). */
    public function replyVia(): string
    {
        return 'sms';
    }

    /** Hovor okno na vrácení nemá. */
    public function undoable(): bool
    {
        return false;
    }

    /** Zpráva čeká ve frontě bez omezení stáří. */
    public function maxQueueHours(): ?int
    {
        return null;
    }

    /** Odpověď parťáka během hovoru zazní v hovoru, ne SMS (rozhodnutí zakladatele 3. 11. 2026; řeší #45). */
    public function spokenReplies(): bool
    {
        return true;
    }

    /** Kanál ve větě o odeslání: „… a poslat ji zákazníkovi telefonem?“ (#277). */
    public function viaWords(): string
    {
        return 'telefonem';
    }
}
