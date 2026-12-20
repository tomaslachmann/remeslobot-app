<?php

namespace App\Domain\Rooms\Outbound;

use App\Domain\People\Person;
use App\Domain\Rooms\Channels\Channel;
use App\Domain\Rooms\Channels\Channels;
use App\Domain\Rooms\Channels\Recipient;
use App\Domain\Rooms\Channels\Transport;
use App\Domain\Rooms\Channels\Transports;

/**
 * Kterými kanály jde zprávu pro příjemce teď doručit: jediné pravidlo pro nabídku kanálů místnosti
 * ({@see CustomerOutbox::offer()}), kontrolu kanálu při odeslání i první zprávu člověku, který ještě nenapsal
 * ({@see PersonContact}, #1921), a jestli jde psát kanálem, který si příjemce přeje (#1996).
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

    /**
     * Adresa příjemce v kanálu `$channel` (číslo, e-mail), na kterou odeslání zprávu pošle: stejná cesta jako při odeslání
     * ({@see Transport::address()}), žádné druhé hledání kontaktu, a jen když zpráva tím kanálem teď půjde doručit
     * ({@see self::reaches()}: ne na vlastní číslo, ne když ovladač nedoručuje). `null`, když kanál adresu nemá nebo
     * zpráva nepůjde.
     */
    public function addressIn(string $channel, Recipient $recipient): ?string
    {
        $found = $this->channels->find($channel);

        return $found !== null && $this->reaches($found, $recipient) ? $this->transports->find($channel)?->address($recipient) : null;
    }

    /**
     * Kanál, kterým chce člověk příjemce dostávat, co mu zahajujeme (`persons.preferred_channel`, #1996), když jím jde
     * zprávu pro `$recipient` teď doručit ({@see self::reaches()}); jinak `null` a platí výchozí pravidlo kanálu. Jediné
     * místo přání kanálu pro nabídku kanálů člověka ({@see PersonContact::offer()}) i zahajovanou zprávu bez volby
     * kanálu ({@see CustomerOutbox::send()}). Čte ve firmě z kontextu volajícího.
     */
    public function preferred(Recipient $recipient): ?string
    {
        $wish = $recipient->personId === null ? null : Person::query()->whereKey($recipient->personId)->value('preferred_channel');
        $channel = is_string($wish) ? $this->channels->find($wish) : null;

        return $channel !== null && $this->reaches($channel, $recipient) ? $channel->name() : null;
    }
}
