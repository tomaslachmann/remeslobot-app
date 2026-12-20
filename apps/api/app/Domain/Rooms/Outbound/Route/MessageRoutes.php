<?php

namespace App\Domain\Rooms\Outbound\Route;

use App\Domain\Rooms\Channels\Channels;
use App\Domain\Rooms\Outbound\CustomerOutbox;
use App\Domain\Rooms\Outbound\Initiated\InitiatedChannel;
use App\Domain\Rooms\Outbound\OutboundContent;
use App\Domain\Rooms\Outbound\ReachableChannels;
use App\Domain\Rooms\Outbound\RefuseOutbound;
use App\Domain\Rooms\Outbound\ReplyChannel;
use App\Domain\Rooms\RoomRedirect;
use App\Domain\Rooms\RoomTimeline;
use Illuminate\Contracts\Container\Container;
use LogicException;

/**
 * Jediné pravidlo výběru kanálu zprávy zákazníkovi (rozhodnutí zakladatele 3. 11. 2026: „když zákazník píše sms
 * odpovídáme sms, pokud neřekne zavolejte mi a naopak“; celé pravidlo popisuje {@see CustomerOutbox::send()}):
 * používá ho odeslání i karta schválení, která řemeslníkovi ukáže, kudy zpráva půjde teď (#788). Vrací, kudy
 * půjde, nebo odmítnutí hranice s kódem. Čte ve firmě z `CompanyContext::run()` volajícího.
 */
final readonly class MessageRoutes
{
    public function __construct(
        private Container $container,
        private RoomTimeline $timeline,
        private Channels $channels,
        private ReachableChannels $reachable,
        private ReplyChannel $replyChannel,
    ) {}

    /**
     * @param  bool  $partOfConversation  odpověď v rozhovoru na hovor ({@see OutboundContent::partOfConversation()})
     * @param  string|null  $replyTo  vstup místnosti, na který zpráva odpovídá
     * @param  string|null  $via  kanál na přání nebo výběr řemeslníka, jinak `null`
     * @param  bool  $reachableOnly  jen kanálem, kterým jde zprávu teď doručit
     */
    public function choose(string $companyId, string $roomId, bool $partOfConversation, ?string $replyTo, ?string $via, bool $reachableOnly): MessageRoute|RefuseOutbound
    {
        $room = RoomRedirect::find($roomId);
        if ($room === null) {
            return RefuseOutbound::nowhere($roomId, $replyTo);
        }
        $roomId = $room->id;
        $inbound = $this->timeline->replyInput($roomId, $replyTo);
        // Zahajovaná zpráva bez volby kanálu jde kanálem přání (#1996); jediné pravidlo kanálu zahajované zprávy je v InitiatedChannel.
        $preferred = $via === null && $replyTo === null && ! $partOfConversation ? $this->container->make(InitiatedChannel::class)->wish($companyId, $roomId, $inbound?->id) : null;
        [$via, $reachableOnly] = $preferred === null ? [$via, $reachableOnly] : [$preferred, true];
        if ($inbound === null && ($replyTo !== null || $via === null || ! $reachableOnly)) {
            return RefuseOutbound::nowhere($roomId, $replyTo);
        }
        $asked = $via === null ? null : $this->channels->find($via);
        if ($via !== null && $asked === null) {
            return RefuseOutbound::unknownChannel($roomId, $replyTo, $via);
        }
        // Kanál na přání zákazníka mluvený = hovor; jinak jen odpověď v rozhovoru na hovor.
        $spoken = $asked !== null ? $asked->spokenReplies() : ($inbound !== null && $this->channels->get($inbound->channel)->spokenReplies() && $partOfConversation);

        if ($spoken) {
            return RefuseOutbound::spoken($roomId, $replyTo);
        }
        $channel = $asked?->replyVia() ?? $this->replyChannel->of($inbound ?? throw new LogicException('Bez vstupu jde zpráva jen vybraným kanálem.'));
        $route = new MessageRoute($companyId, $roomId, $channel, $inbound?->id);

        return $reachableOnly && ! $this->reachable->reaches($this->channels->get($channel), $route->recipient())
            ? RefuseOutbound::unreachable($roomId, $replyTo, $channel)
            : $route;
    }
}
