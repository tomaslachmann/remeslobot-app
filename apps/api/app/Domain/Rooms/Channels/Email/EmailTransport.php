<?php

namespace App\Domain\Rooms\Channels\Email;

use App\Domain\Email\Drivers\EmailDriver;
use App\Domain\Email\EmailMessage;
use App\Domain\People\Identifiers\PersonIdentifier;
use App\Domain\People\Person;
use App\Domain\Rooms\Channels\DispatchResult;
use App\Domain\Rooms\Channels\OutgoingMessage;
use App\Domain\Rooms\Channels\Recipient;
use App\Domain\Rooms\Channels\Transport;
use App\Support\Tenancy\CompanyContext;

/**
 * Odeslání e-mailu (#244) přes port e-mailu ({@see EmailDriver}, ovladač podle `email.driver`). Zpráva jde z adresy
 * parťáka firmy ({@see EmailDriver::senderAddress()}); firma bez adresy e-mail nenabízí a neposílá (`failed`,
 * `no_sender_address`).
 *
 * Adresa příjemce je jen z identifikátorů člověka, kterému zpráva patří (autor zprávy, na kterou odpovídá; jinak člověk
 * místnosti), nikdy od modelu: adresa, ze které ta zpráva přišla, jinak nejstarší jeho adresa. Adresa, na kterou si
 * člověk stěžoval jako na spam, se nevybere ({@see Person::reachableIdentifiers()}, #1594). Bez člověka nemá kam poslat
 * (`failed`, `no_address`), bez adresy taky ne (`failed`, `no_email_address`). Na adresu parťáka samotného e-mail
 * neodejde: ochrana proti smyčce (`failed`, `own_address`).
 *
 * Výsledek ovladače se převezme beze změny. Dohledání vrací „pořád se neví“: SES stav zprávy dohledat neumí, rozhodne
 * událost od poskytovatele (`SesStatusReceipts`, #1594), nebo po třech dohledáních řemeslník (#36).
 */
final readonly class EmailTransport implements Transport
{
    public function __construct(private EmailDriver $driver, private EmailChannel $channel) {}

    public function name(): string
    {
        return 'email';
    }

    public function send(OutgoingMessage $message): DispatchResult
    {
        $from = $this->driver->senderAddress($message->companyId);
        if ($from === null) {
            return DispatchResult::failed('no_sender_address');
        }
        if ($message->personId === null) {
            return DispatchResult::failed('no_address');
        }
        $to = $this->addressOf($message->companyId, $message->personId, $message->senderIdentifierId);
        if ($to === null) {
            return DispatchResult::failed('no_email_address');
        }
        if ($to === $from) {
            return DispatchResult::failed('own_address');
        }

        return $this->driver->send(new EmailMessage($message->companyId, $from, $to, $message->body, $message->reference));
    }

    public function lookup(OutgoingMessage $message): DispatchResult
    {
        return DispatchResult::unknown();
    }

    /** Ovladač doručuje, firma má adresu parťáka a člověk, kterému zpráva patří, má jinou adresu, na kterou jde psát. */
    public function reaches(Recipient $recipient): bool
    {
        if (! $this->driver->delivers() || $recipient->personId === null) {
            return false;
        }
        $from = $this->driver->senderAddress($recipient->companyId);
        $to = $this->addressOf($recipient->companyId, $recipient->personId, $recipient->senderIdentifierId);

        return $from !== null && $to !== null && $to !== $from;
    }

    /**
     * Adresa člověka (normalizovaná), na kterou jde e-mail: identifikátor `$preferredId`, když je jeho a jde na něj psát,
     * jinak nejstarší taková; `null`, když žádnou nemá.
     */
    private function addressOf(string $companyId, string $personId, ?string $preferredId): ?string
    {
        return CompanyContext::run($companyId, function () use ($personId, $preferredId): ?string {
            $addresses = Person::query()->with('identifiers')->find($personId)?->reachableIdentifiers()
                ->where('type', $this->channel->senderIdentifierType())
                ->sortBy(fn (PersonIdentifier $identifier) => [$identifier->created_at?->getTimestamp(), $identifier->id])
                ->values();
            if ($addresses === null || $addresses->isEmpty()) {
                return null;
            }

            return ($addresses->firstWhere('id', $preferredId) ?? $addresses->first())->value_normalized;
        });
    }
}
