<?php

namespace App\Domain\Rooms\Channels\Phone;

use App\Domain\Rooms\Channels\Channel;

/**
 * Telefon: hovor nebo vzkaz z něj (#45); volajícího označí číslo, skryté číslo je neplatné.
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
}
