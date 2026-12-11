<?php

namespace App\Domain\Rooms\Outbound;

use App\Domain\Rooms\Channels\Channel;
use App\Domain\Rooms\Channels\Channels;
use App\Domain\Rooms\Channels\Recipient;
use App\Domain\Rooms\Channels\Transport;
use App\Domain\Rooms\Channels\Transports;

/**
 * Kterými kanály jde zprávu pro příjemce teď doručit: jediné pravidlo pro nabídku kanálů místnosti
 * ({@see CustomerOutbox::offer()}), kontrolu kanálu při odeslání i první zprávu člověku, který ještě nenapsal
 * ({@see PersonContact}, #1921).
 */
final readonly class ReachableChannels
{
    public function __construct(private Channels $channels, private Transports $transports) {}

    /**
     * Jména kanálů pro `$recipient` v pořadí registru.
     *
     * @return list<string>
     */
    public function of(Recipient $recipient): array
    {
        return array_values(array_map(
            fn (Channel $channel) => $channel->name(),
            array_filter($this->channels->all(), fn (Channel $channel) => $this->reaches($channel, $recipient)),
        ));
    }

    /**
     * Jde kanálem `$channel` zprávu pro `$recipient` teď doručit? Kanál není mluvený, má
     * registrované odeslání a odeslání má kam poslat ({@see Transport::reaches()}).
     */
    public function reaches(Channel $channel, Recipient $recipient): bool
    {
        $transport = $this->transports->find($channel->name());

        return ! $channel->spokenReplies() && $transport !== null && $transport->reaches($recipient);
    }
}
