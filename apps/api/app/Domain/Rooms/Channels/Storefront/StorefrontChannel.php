<?php

namespace App\Domain\Rooms\Channels\Storefront;

use App\Domain\Rooms\Channels\Channel;

/**
 * Výloha (CONTEXT: Výloha). Odesílatele zná z podepsané relace zákazníka (#23), identifikátorem ho neoznačuje.
 */
final class StorefrontChannel implements Channel
{
    public function name(): string
    {
        return 'storefront';
    }

    public function senderIdentifierType(): ?string
    {
        return null;
    }

    public function replyVia(): string
    {
        return $this->name();
    }

    /** Živý chat okno na vrácení nemá. */
    public function undoable(): bool
    {
        return false;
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

    /** Kanál ve větě o odeslání: „… a poslat ji zákazníkovi do výlohy?“ (#277). */
    public function viaWords(): string
    {
        return 'do výlohy';
    }
}
