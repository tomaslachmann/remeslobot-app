<?php

namespace App\Domain\Rooms\Channels\Share;

use App\Domain\Rooms\Channels\QuarantinedChannel;

/**
 * Sdílení do parťáka (#85): řemeslník vloží do místnosti, kterou zvolí, obsah od zákazníka
 * z jiné cesty. Zpráva má `author_kind = tradesman` (vložil ji řemeslník) a `author_person_id`
 * toho, kdo skutečně psal. Odesílatele identifikátorem neoznačuje.
 */
final class ShareChannel implements QuarantinedChannel
{
    public function name(): string
    {
        return 'share';
    }

    public function senderIdentifierType(): ?string
    {
        return null;
    }

    public function replyVia(): string
    {
        return $this->name();
    }

    /** Sdílení je jen příchozí cesta, okno na vrácení nemá. */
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

    /** Kanál ve větě o odeslání: „… a poslat ji zákazníkovi sdílením?“ (#277). */
    public function viaWords(): string
    {
        return 'sdílením';
    }
}
