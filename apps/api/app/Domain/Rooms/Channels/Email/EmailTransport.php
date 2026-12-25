<?php

namespace App\Domain\Rooms\Channels\Email;

use App\Domain\Email\Drivers\EmailDriver;
use App\Domain\Email\EmailMessage;
use App\Domain\Email\Inbound\AssistantAddresses;
use App\Domain\People\Identifiers\PreferredIdentifier;
use App\Domain\People\Person;
use App\Domain\Rooms\Channels\DispatchResult;
use App\Domain\Rooms\Channels\OutgoingMessage;
use App\Domain\Rooms\Channels\Recipient;
use App\Domain\Rooms\Channels\Transport;
use App\Domain\Rooms\EmailThreads\EmailThread;
use App\Support\Tenancy\CompanyContext;

/**
 * Odeslání e-mailu (#244) přes port e-mailu ({@see EmailDriver}, ovladač podle `email.driver`). Ovladač, který nedoručuje,
 * e-mail nenabízí a neposílá (`failed`, `not_delivering`). Zpráva jde z adresy parťáka firmy
 * ({@see EmailDriver::senderAddress()}); firma bez adresy e-mail nenabízí a neposílá (`failed`, `no_sender_address`).
 *
 * Adresa příjemce je jen z identifikátorů člověka, kterému zpráva patří (autor zprávy, na kterou odpovídá; jinak člověk
 * místnosti), nikdy od modelu: adresa, ze které ta zpráva přišla, jinak nejstarší jeho adresa. Adresa, na kterou si
 * člověk stěžoval jako na spam, se nevybere ({@see Person::reachableIdentifiers()}, #1594). Bez člověka nemá kam poslat
 * (`failed`, `no_address`), bez adresy taky ne (`failed`, `no_email_address`). Na adresu parťáka samotného e-mail
 * neodejde: ochrana proti smyčce (`failed`, `own_address`).
 *
 * Předmět říká, o čem zpráva je ({@see EmailSubject}: šablona, shrnutí od modelu u každé zprávy, jinak bez modelu);
 * vzniká až tady, ať platí pro každou cestu do e-mailu, a jen když je kam poslat. Tělo je text zprávy beze změny: oznámení AI (u zprávy parťáka)
 * a podpis „jméno, firma“ (u první zprávy řemeslníka) už v textu jsou pro všechny kanály, e-mail nepřidává nic svého.
 * Zpráva řemeslníka („Píšu sám“) tak nenese nic od parťáka (#2006). Přílohu (PDF nabídky, dokumentu) přidá jen zpráva, která ji má
 * ({@see EmailAttachments}, #2036); když PDF není, e-mail odejde jen s odkazem v textu. Obrázek do těla (platební QR
 * faktury) vloží stejně jen šablona, která ho má ({@see EmailImages}, #1595).
 *
 * Odpověď zákazníka má přijít zpátky do místnosti: e-mail nese adresu parťáka firmy jako `Reply-To`, když příjem
 * e-mailu v tomto prostředí běží ({@see AssistantAddresses::replyTo()}), a odpověď na e-mail zákazníka hlavičky jeho
 * vlákna ({@see EmailThread}, #242).
 *
 * Výsledek ovladače se převezme beze změny. Dohledání vrací „pořád se neví“: SES stav zprávy dohledat neumí, rozhodne
 * událost od poskytovatele (`SesStatusReceipts`, #1594), nebo po třech dohledáních řemeslník (#36).
 */
final readonly class EmailTransport implements Transport
{
    public function __construct(private EmailDriver $driver, private EmailChannel $channel, private EmailSubject $subject, private EmailAttachments $attachments, private EmailImages $images, private AssistantAddresses $addresses) {}

    public function name(): string
    {
        return 'email';
    }

    public function send(OutgoingMessage $message): DispatchResult
    {
        $route = $this->route($message->companyId, $message->personId, $message->senderIdentifierId);
        if (is_string($route)) {
            return DispatchResult::failed($route);
        }

        return $this->driver->send(new EmailMessage(
            $message->companyId, $route[0], $route[1], $this->subject->of($message), $message->body, $message->reference,
            $this->attachments->of($message), $this->images->of($message),
            replyTo: $this->addresses->replyTo($message->companyId),
            headers: EmailThread::of($message->companyId, $message->messageId)?->headers() ?? [],
        ));
    }

    public function lookup(OutgoingMessage $message): DispatchResult
    {
        return DispatchResult::unknown();
    }

    /** Ovladač doručuje, firma má adresu parťáka a člověk, kterému zpráva patří, má jinou adresu, na kterou jde psát. */
    public function reaches(Recipient $recipient): bool
    {
        return ! is_string($this->route($recipient->companyId, $recipient->personId, $recipient->senderIdentifierId));
    }

    public function address(Recipient $recipient): ?string
    {
        return $recipient->personId === null ? null : $this->addressOf($recipient->companyId, $recipient->personId, $recipient->senderIdentifierId);
    }

    /**
     * Odkud a kam e-mail půjde (adresa parťáka, adresa člověka), nebo kód důvodu, proč nepůjde. Jedno pravidlo pro odeslání
     * i nabídku: ovladač, který nedoručuje (falešný mimo `local` a `testing`), zprávu nevezme ani při odeslání, ať zpráva
     * neskončí „odeslaná“, která nikam nedošla.
     *
     * @return array{string, string}|string
     */
    private function route(string $companyId, ?string $personId, ?string $preferredId): array|string
    {
        if (! $this->driver->delivers()) {
            return 'not_delivering';
        }
        $from = $this->driver->senderAddress($companyId);
        if ($from === null) {
            return 'no_sender_address';
        }
        if ($personId === null) {
            return 'no_address';
        }
        $to = $this->addressOf($companyId, $personId, $preferredId);
        if ($to === null) {
            return 'no_email_address';
        }

        // Adresa v e-mailu velikost písmen nerozlišuje; uložená je normalizovaná, adresa parťáka z ovladače nemusí.
        return mb_strtolower($to) === mb_strtolower($from) ? 'own_address' : [$from, $to];
    }

    /**
     * Adresa člověka (normalizovaná), na kterou jde e-mail ({@see PreferredIdentifier}); `null`, když žádnou nemá.
     */
    private function addressOf(string $companyId, string $personId, ?string $preferredId): ?string
    {
        return CompanyContext::run($companyId, function () use ($personId, $preferredId): ?string {
            $addresses = Person::query()->with('identifiers')->find($personId)?->reachableIdentifiers()
                ->where('type', $this->channel->senderIdentifierType());

            return $addresses === null ? null : PreferredIdentifier::of($addresses, $preferredId)?->value_normalized;
        });
    }
}
