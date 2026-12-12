<?php

namespace App\Domain\Proposals\Commands\Outcome;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Company\Company;
use App\Domain\CustomerPortal\Messages\PortalMessageOutcome;
use App\Domain\CustomerPortal\Messages\PortalMessageRecipient;
use App\Domain\CustomerPortal\Messages\PortalMessages;
use App\Domain\Documents\Document;
use App\Domain\Documents\Messages\Issued\IssuedMessageKey;
use App\Domain\Documents\Types\DocumentTypes;
use App\Domain\Documents\Types\SentToCustomer;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\ReportsOutcome;
use App\Domain\Rooms\Channels\Channels;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\SpokenTime;
use LogicException;

/**
 * Zpráva zákazníkovi s dokladem, který karta právě vystavila (faktura #277, dobropis #1447): jeden souhlas doklad
 * vystaví a {@see self::send()} pošle zákazníkovi šablonu dokladu s odkazem do portálu ({@see PortalMessages}) kanálem
 * z karty; {@see self::note()} pak doplní větu souhlasu ({@see ReportsOutcome}), kudy odkaz odchází, kdy odejde, když
 * čeká na ráno, nebo proč neodešel. Kanál je ze zařazené zprávy, důvod uložený při odeslání
 * ({@see PortalMessages::outcome()}), ne dnešní stav zákazníka; zpráva, která se vrátila nebo stáhla dřív, než odešla,
 * je neodeslaná se svým stavem (čte se živě). Doklad dodá jen druh do klíče zprávy a slova ({@see PortalMessageWording});
 * šablonu a její tvrzení dodá modul typu dokladu ({@see SentToCustomer}), takže se podle druhu dokladu
 * nevětví. Touž šablonou pošle doklad znovu karta „Poslat znovu?“ ({@see self::resend()}, #1512).
 */
final readonly class IssuedDocumentMessage
{
    public function __construct(private PortalMessages $messages, private Channels $channels, private DocumentTypes $types) {}

    /**
     * Vystavený doklad z výsledku `$issued` pošle zákazníkovi kanálem z karty (`$command->input['channel']`) šablonou
     * svého typu ({@see SentToCustomer}; tvrzení skládá až odeslání nad vystaveným dokladem) v téže transakci
     * exekutoru jako vystavení; karta bez kanálu nic neposílá, jen se zapíše proč. Výsledek vystavení vrací vždy:
     * odeslání běží v uloženém bodě, takže odmítnutí ani chyba (i při skládání tvrzení) vystavení nevrátí. Opakované
     * provedení zprávu podruhé nezařadí (klíč zprávy je z dokladu, {@see IssuedMessageKey}).
     */
    public function send(Result $issued, Actor $actor, ApprovedCommand $command): Result
    {
        $channel = $command->input['channel'] ?? null;
        $id = $issued->data['document_id'] ?? null;
        $document = is_string($id) ? CompanyContext::run($command->companyId, fn () => Document::query()->find($id)) : null;
        if ($document !== null) {
            $this->deliver($actor, $document, IssuedMessageKey::of($document), is_string($channel) ? $channel : null, followUp: true);
        }

        return $issued;
    }

    /**
     * Pošle vystavený doklad `$document` zákazníkovi znovu kanálem `$channel` pod klíčem `$messageKey` (#1512): touž
     * šablonou a cestou jako po vystavení, na výslovný souhlas řemeslníka, takže v noci na ráno nečeká. Pod klíčem, který
     * už výsledek má, vrátí ten.
     */
    public function resend(Actor $actor, Document $document, string $channel, string $messageKey): PortalMessageOutcome
    {
        return $this->deliver($actor, $document, $messageKey, $channel, followUp: false);
    }

    /** Věta souhlasu o zprávě s dokladem `$document`; prázdná, když se zpráva ještě neposílala. */
    public function note(Document $document, PortalMessageWording $wording): string
    {
        return $this->noteOf($document->company_id, IssuedMessageKey::of($document), $wording);
    }

    /**
     * Věta souhlasu o zprávě s odkazem do portálu pod klíčem `$messageKey` firmy `$companyId` slovy `$wording`; prázdná,
     * když se zpráva ještě neposílala. Sdílí ji každý úkon, který po souhlasu posílá zprávu s odkazem (doklad, nabídka
     * #1530), takže věta o kanálu, ránu i důvodu neodeslání má jednu definici.
     */
    public function noteOf(string $companyId, string $messageKey, PortalMessageWording $wording): string
    {
        $message = $this->messages->outcome($companyId, $messageKey);
        if ($message === null) {
            return '';
        }
        if ($message->channel === null || $message->heldUntil === null || $wording->held === null) {
            return (string) $wording->phrase($this->channels, $message->channel, $message->code);
        }
        $when = SpokenTime::on($message->heldUntil, Company::query()->findOrFail($companyId)->timezone);

        return sprintf($wording->held, $this->channels->get($message->channel)->viaWords(), $when);
    }

    /** Zpráva s dokladem šablonou jeho typu; doklad zakázky i doklad na člověka bez zakázky (#1907), odkaz podle vlastníka. */
    private function deliver(Actor $actor, Document $document, string $messageKey, ?string $channel, bool $followUp): PortalMessageOutcome
    {
        $type = $this->types->get($document->doc_type);
        if (! $type instanceof SentToCustomer) {
            throw new LogicException("Typ dokladu {$document->doc_type} se zákazníkovi neposílá.");
        }
        $recipient = CompanyContext::run($document->company_id, fn () => PortalMessageRecipient::ofDocument($document));

        return $this->messages->send($actor, $recipient, $type->issuedTemplate(), $messageKey, $channel, fn (): array => $type->issuedClaims(Document::query()->findOrFail($document->id)), followUp: $followUp);
    }
}
