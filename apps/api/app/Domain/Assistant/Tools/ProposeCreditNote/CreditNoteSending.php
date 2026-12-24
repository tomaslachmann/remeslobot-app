<?php

namespace App\Domain\Assistant\Tools\ProposeCreditNote;

use App\Domain\CustomerPortal\Messages\PortalLinkSharing;
use App\Domain\CustomerPortal\Messages\PortalMessageOutcome;
use App\Domain\CustomerPortal\Messages\PortalMessageRecipient;
use App\Domain\CustomerPortal\Messages\PortalMessages;
use App\Domain\Documents\Customer\ErasedCustomerDocuments;
use App\Domain\Documents\Document;
use App\Domain\Proposals\Commands\IssueCreditNote\IssueCreditNoteCommand;
use App\Domain\Proposals\Commands\Outcome\PortalMessageWording;
use App\Domain\Rooms\Channels\Channels;

/**
 * Kudy dobropis po souhlasu odejde zákazníkovi (#1447): kanál a důvod, proč neodejde, do vstupu karty
 * {@see IssueCreditNoteCommand} a věta pro Báru, co se se zprávou po souhlasu stane, stejně jako u karty faktury
 * (`InvoiceCards`, rozhoduje {@see PortalMessageWording}). Kanál vybírá {@see PortalMessages::defaultChannel()}, tedy týž
 * jako u faktury; důvod nese `preview.unsent` jako karta faktury.
 */
final class CreditNoteSending
{
    /** TODO(#746): změna textu pro model bez evalu. */
    public const string SENDS = ' Po jeho souhlasu se dobropis vystaví a odkaz na něj odejde zákazníkovi %s; dokud neschválí, neříkej, že odešel.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string UNSENT = ' Zákazník nemá kontakt, kudy mu dobropis poslat, takže se po souhlasu jen vystaví: řekni to řemeslníkovi a zeptej se ho na kontakt na zákazníka.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string REFUSED = ' Zákazník řekl, ať mu nepíšeme, takže se dobropis po souhlasu jen vystaví a neodejde mu: řekni to řemeslníkovi.';

    /** Zákazník kontakt má, ale teď na něj psát nejde (#2035, {@see PortalLinkSharing}). TODO(#746): změna textu pro model bez evalu. */
    public const string UNREACHABLE = ' Zákazník kontakt má, ale teď na něj dobropis poslat nejde, takže se po souhlasu jen vystaví: řekni to řemeslníkovi.'.PortalLinkSharing::SAY;

    /** Kde řemeslník dobropis najde: seznam dokladů v aplikaci dobropisy neukazuje. Jedna věta i pro jiné nástroje (#297). */
    public const string PDF_AT_CARD = 'PDF dobropisu otevře tady v rozhovoru u vyřízené karty.';

    /**
     * Zákazník faktury má vymazané údaje (#297): kontakt nemá a nový k němu zapsat nejde. Seznam dokladů v aplikaci
     * dobropisy neukazuje, PDF se otevírá u vyřízené karty. TODO(#746): změna textu pro model bez evalu.
     */
    public const string ERASED = ' Zákazník má vymazané osobní údaje, takže se dobropis po souhlasu jen vystaví a neodejde mu: řekni to řemeslníkovi. Na kontakt ani na jméno se neptej; '.self::PDF_AT_CARD;

    /** Co Bára řekne o kartě bez kanálu podle kódu `preview.unsent`; jiný kód je {@see self::UNSENT}. */
    private const array UNSENT_BY_CODE = [
        PortalMessageOutcome::CUSTOMER_REFUSED => self::REFUSED,
        PortalMessageOutcome::UNREACHABLE => self::UNREACHABLE,
    ];

    /**
     * Kanál a důvod pro vstup karty dobropisu k faktuře `$invoice`: zákazník dobropisu je zákazník faktury. Čte ve firmě
     * z kontextu volajícího.
     *
     * @return array{channel: string|null, preview: array{unsent: string|null}}
     */
    public static function input(Document $invoice): array
    {
        $messages = app(PortalMessages::class);
        $recipient = PortalMessageRecipient::ofDocument($invoice);
        $channel = $messages->defaultChannel($recipient);

        return ['channel' => $channel, 'preview' => ['unsent' => $channel === null ? $messages->unsentReason($recipient) : null]];
    }

    /**
     * Věta pro Báru podle vstupu karty `$card` dobropisu k faktuře `$invoice`: kudy dobropis po souhlasu odejde, nebo
     * proč neodejde. Čte ve firmě z kontextu volajícího.
     *
     * @param  array<array-key, mixed>  $card
     */
    public static function said(Document $invoice, array $card): string
    {
        if (ErasedCustomerDocuments::includes($invoice)) {
            return self::ERASED;
        }
        $wording = new PortalMessageWording(self::SENDS, self::UNSENT_BY_CODE, self::UNSENT);

        return $wording->phrase(app(Channels::class), $card['channel'] ?? null, data_get($card, 'preview.unsent')) ?? self::UNSENT;
    }
}
