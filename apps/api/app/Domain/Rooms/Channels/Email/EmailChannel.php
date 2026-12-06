<?php

namespace App\Domain\Rooms\Channels\Email;

use App\Domain\Rooms\Channels\QuarantinedChannel;

/**
 * E-mail parťáka: odesílatele označí adresa od poskytovatele.
 */
final class EmailChannel implements QuarantinedChannel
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

    /** E-mail starší 24 h sám neodejde, rozhodne řemeslník (rozhodnutí zakladatele 3. 11. 2026). */
    public function maxQueueHours(): int
    {
        return 24;
    }

    /** Odpověď v rozhovoru se píše. */
    public function spokenReplies(): bool
    {
        return false;
    }

    /** Kanál ve větě o odeslání: „… a poslat ji zákazníkovi e-mailem?“ (#277). */
    public function viaWords(): string
    {
        return 'e-mailem';
    }
}
