<?php

namespace App\Domain\Rooms\Channels\Sms;

use App\Domain\Rooms\Channels\QuarantinedChannel;

/**
 * SMS: odesílatele označí telefonní číslo od poskytovatele.
 */
final class SmsChannel implements QuarantinedChannel
{
    public function name(): string
    {
        return 'sms';
    }

    public function senderIdentifierType(): string
    {
        return 'phone';
    }

    public function replyVia(): string
    {
        return $this->name();
    }

    /** SMS jde vrátit do konce okna. */
    public function undoable(): bool
    {
        return true;
    }

    /** Zpráva čeká ve frontě bez omezení stáří. */
    public function maxQueueHours(): ?int
    {
        return null;
    }

    /** Odpověď v rozhovoru se píše. */
    public function spokenReplies(): bool
    {
        return false;
    }

    /** Kanál ve větě o odeslání: „… a poslat ji zákazníkovi SMS?“ (#277). */
    public function viaWords(): string
    {
        return 'SMS';
    }
}
