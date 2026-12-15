<?php

namespace App\Domain\Rooms\Outbound\Initiated;

use App\Domain\Rooms\Outbound\CustomerOutbox;
use App\Domain\Rooms\Outbound\Dispatch\Addressee;
use App\Domain\Rooms\Outbound\PersonContact;
use App\Domain\Rooms\Outbound\ReachableChannels;
use App\Domain\Rooms\Outbound\ReplyChannel;
use App\Domain\Rooms\RoomRedirect;
use App\Domain\Rooms\RoomTimeline;

/**
 * Kanál zprávy, kterou zahajujeme (neodpovídá na vstup a není odpovědí v rozhovoru), když kanál nikdo nevybral: jediné
 * místo tohoto pravidla. Používá ho hranice odchozích zpráv při odeslání ({@see CustomerOutbox::send()}) a podle něj
 * se Hlídač dozví o představení (`WatcherOpening`) a kontrola jeho zprávy dostane pokyny kanálu (`write_customer`), #2033.
 *
 * Pořadí: člověku, který ještě nenapsal, první kanál jeho zapsaného kontaktu ({@see PersonContact::firstChannel()},
 * #1921; přání v něm už je); jinak kanál, který si přeje, když jím jde psát ({@see self::wish()}, #1996, zakladatel
 * 13. 12. 2026: „Vše, co zahajujeme“); jinak psaná odpověď na jeho poslední zprávu ({@see ReplyChannel::of()}). Čte ve
 * firmě z `CompanyContext::run()` volajícího.
 */
final readonly class InitiatedChannel
{
    public function __construct(private PersonContact $contact, private ReachableChannels $reachable, private ReplyChannel $replyChannel, private RoomTimeline $timeline) {}

    /** Kanál zahajované zprávy do místnosti `$roomId`; `null`, když místnost zmizela nebo jí není kudy psát. */
    public function of(string $roomId): ?string
    {
        $room = RoomRedirect::find($roomId);
        $inbound = $room === null ? null : $this->timeline->replyInput($room->id, null);
        if ($room === null || $inbound === null) {
            return $room === null ? null : $this->contact->firstChannel($room->id);
        }

        return $this->wish($room->company_id, $room->id, $inbound->id) ?? $this->replyChannel->of($inbound);
    }

    /**
     * Kanál, který si příjemce zprávy místnosti `$roomId` (s posledním vstupem `$inboundId`) přeje, když jím jde psát
     * ({@see ReachableChannels::preferred()}); jinak `null`.
     */
    public function wish(string $companyId, string $roomId, ?string $inboundId): ?string
    {
        return $this->reachable->preferred(Addressee::recipient($companyId, $roomId, $inboundId));
    }
}
