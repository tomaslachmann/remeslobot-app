<?php

namespace App\Domain\Rooms\Channels\Portal;

use App\Domain\Rooms\Channels\Channels;
use App\Domain\Rooms\Channels\QuarantinedChannel;
use App\Domain\Rooms\Channels\RoomReplyChannel;
use App\Domain\Rooms\RoomMessage;

/**
 * Portál zákazníka (CONTEXT: Portál, #274): dotaz z formuláře „Mám dotaz“ na stránce z osobního odkazu.
 * Odesílatele zná z odkazu, identifikátorem ho neoznačuje. Text píše zákazník volně jako mail nebo SMS
 * a odpověď nespěchá, proto jde přes karanténu.
 *
 * Do portálu se neodpovídá. Odpověď jde kanálem, kterým zákazník dostal odkaz, a když ho nejde zjistit,
 * posledním kanálem místnosti (rozhodnutí orchestrátora 22. 11. 2026, #274). Odkaz dnes žádným kanálem
 * neodchází (vydání z mobilu ani nástroj zatím nejsou, ADR 0047), takže platí poslední jiný kanál místnosti,
 * převedený na jeho kanál psané odpovědi (na hovor SMS). Místnost bez jiné zprávy dostane SMS jako hovor (ADR 0036).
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

    /** Záloha, když místnost jiný kanál nemá. */
    public function replyVia(): string
    {
        return 'sms';
    }

    public function replyFor(RoomMessage $inbound): string
    {
        $last = RoomMessage::query()
            ->where('room_id', $inbound->room_id)
            ->where('channel', '<>', $this->name())
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->value('channel');

        // Registr kanálů se tu bere až při volání: sestavuje se z kanálů včetně tohoto.
        return is_string($last) ? app(Channels::class)->get($last)->replyVia() : $this->replyVia();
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
}
