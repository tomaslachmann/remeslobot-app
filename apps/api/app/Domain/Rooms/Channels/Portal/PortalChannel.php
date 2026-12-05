<?php

namespace App\Domain\Rooms\Channels\Portal;

use App\Domain\Rooms\Channels\QuarantinedChannel;
use App\Domain\Rooms\Channels\RoomReplyChannel;

/**
 * Portál zákazníka (CONTEXT: Portál, #274): dotaz z formuláře „Mám dotaz“ na stránce z osobního odkazu.
 * Odesílatele zná z odkazu, identifikátorem ho neoznačuje. Text píše zákazník volně jako mail nebo SMS
 * a odpověď nespěchá, proto jde přes karanténu.
 *
 * Do portálu se neodpovídá ({@see RoomReplyChannel}): odpověď jde kanálem, kterým autor dotazu naposledy psal
 * jinudy (příchozí zpráva, převedená na kanál psané odpovědi, na hovor SMS), jinak SMS (rozhodnutí orchestrátora
 * k review #1388: odkaz nenese kanál, kterým odešel, ADR 0047).
 */
final class PortalChannel implements QuarantinedChannel, RoomReplyChannel
{
    public function name(): string
    {
        return 'portal';
    }

    public function senderIdentifierType(): ?string
    {
        return null;
    }

    /** Záloha, když autor jinudy nepsal. */
    public function replyVia(): string
    {
        return 'sms';
    }

    /** Portálem nic neodchází, okno na vrácení nemá. */
    public function undoable(): bool
    {
        return false;
    }

    /** Zpráva čeká ve frontě bez omezení stáří. */
    public function maxQueueHours(): ?int
    {
        return null;
    }

    /** Odpověď se píše. */
    public function spokenReplies(): bool
    {
        return false;
    }

    /** Kanál ve větě o odeslání: „… a poslat ji zákazníkovi do portálu?“ (#277). */
    public function viaWords(): string
    {
        return 'do portálu';
    }
}
