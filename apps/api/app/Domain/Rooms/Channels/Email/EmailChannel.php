<?php

namespace App\Domain\Rooms\Channels\Email;

use App\Domain\Rooms\Channels\Channel;

/**
 * E-mail parťáka: odesílatele označí adresa od poskytovatele.
 */
final class EmailChannel implements Channel
{
    public function name(): string
    {
        return 'email';
    }

    public function senderIdentifierType(): string
    {
        return 'email';
    }

    public function replyVia(): string
    {
        return $this->name();
    }

    /** Mail jde vrátit do konce okna. */
    public function undoable(): bool
    {
        return true;
    }
}
