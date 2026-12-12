<?php

namespace App\Domain\Proposals\Commands\Outcome;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Company\Company;
use App\Domain\CustomerPortal\Messages\PortalMessageRecipient;
use App\Domain\CustomerPortal\Messages\PortalMessages;
use App\Domain\Documents\Document;
use App\Domain\Documents\Messages\Issued\IssuedMessageKey;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\ReportsOutcome;
use App\Domain\Rooms\Channels\Channels;
use App\Domain\Rooms\Outbound\Templates\TemplateClaim;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\SpokenTime;
use Closure;

/**
 * Zpráva zákazníkovi s dokladem, který karta právě vystavila (faktura #277, dobropis #1447): jeden souhlas doklad
 * vystaví a {@see self::send()} pošle zákazníkovi šablonu dokladu s odkazem do portálu ({@see PortalMessages}) kanálem
 * z karty; {@see self::note()} pak doplní větu souhlasu ({@see ReportsOutcome}), kudy odkaz odchází, kdy odejde, když
 * čeká na ráno, nebo proč neodešel. Kanál je ze zařazené zprávy, důvod uložený při odeslání
 * ({@see PortalMessages::outcome()}), ne dnešní stav zákazníka; zpráva, která se vrátila nebo stáhla dřív, než odešla,
 * je neodeslaná se svým stavem (čte se živě). Doklad dodá jen druh do klíče zprávy, šablonu, tvrzení a slova
 * ({@see PortalMessageWording}); podle druhu dokladu se tu nevětví.
 */
final readonly class IssuedDocumentMessage
{
    public function __construct(private PortalMessages $messages, private Channels $channels) {}

    /**
     * Vystavený doklad z výsledku `$issued` pošle zákazníkovi kanálem z karty (`$command->input['channel']`) šablonou
     * `$templateId` s tvrzeními `$claims` (skládá je až odeslání nad vystaveným dokladem) v téže transakci exekutoru
     * jako vystavení; karta bez kanálu nic neposílá, jen se zapíše proč. Výsledek vystavení vrací vždy: odeslání běží
     * v uloženém bodě, takže odmítnutí ani chyba (i při skládání tvrzení) vystavení nevrátí. Opakované provedení
     * zprávu podruhé nezařadí (klíč zprávy je z dokladu, {@see IssuedMessageKey}).
     *
     * @param  Closure(Document): list<TemplateClaim>  $claims
     */
    public function send(Result $issued, Actor $actor, ApprovedCommand $command, string $templateId, Closure $claims): Result
    {
        $channel = $command->input['channel'] ?? null;
        $id = $issued->data['document_id'] ?? null;
        $document = is_string($id) ? CompanyContext::run($command->companyId, fn () => Document::query()->find($id)) : null;
        // Doklad zakázky i doklad na člověka bez zakázky (#1907): odkaz vydá zpráva podle vlastníka dokladu.
        if ($document !== null) {
            $recipient = CompanyContext::run($command->companyId, fn () => PortalMessageRecipient::ofDocument($document));
            $this->messages->send($actor, $recipient, $templateId, IssuedMessageKey::of($document), is_string($channel) ? $channel : null, fn (): array => $claims(Document::query()->findOrFail($document->id)), followUp: true);
        }

        return $issued;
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
}
