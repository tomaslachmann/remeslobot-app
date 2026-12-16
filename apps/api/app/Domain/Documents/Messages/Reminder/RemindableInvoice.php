<?php

namespace App\Domain\Documents\Messages\Reminder;

use App\Domain\Documents\Billing\DocumentBilling;
use App\Domain\Documents\Customer\CustomerDocuments;
use App\Domain\Documents\Document;
use App\Domain\Documents\Payment\IssuedPayment;
use App\Support\Time\LocalDate;
use Illuminate\Support\Str;

/**
 * Faktura, ke které jde poslat připomínku platby (#53): vystavená a ke dni firmy otevřená (k úhradě nebo po splatnosti,
 * {@see DocumentBilling}), tedy nezaplacená a bez dobropisu na celou částku. Jediné místo tohoto pravidla pro nabídku
 * myšlení (při volání i schválení karty) i přeověření před odesláním. Čte ve firmě z `CompanyContext::run()` volajícího.
 */
final class RemindableInvoice
{
    /** Vystavený doklad `$documentId`, s `$customerId` jen doklad toho zákazníka ({@see CustomerDocuments}); jinak `null`. */
    public static function find(string $documentId, ?string $customerId = null): ?Document
    {
        if (! Str::isUuid($documentId)) {
            return null;
        }
        $query = Document::query()->whereKey($documentId)->where('state', Document::ISSUED);

        return ($customerId === null ? $query : CustomerDocuments::of($query, $customerId))->first();
    }

    /** Je doklad `$document` ke dni `$today` firmy otevřený? */
    public static function open(Document $document, LocalDate $today): bool
    {
        return DocumentBilling::state($document, $today)->isOpen();
    }

    /** Tvrzení připomínky dokladu `$document` se zbytkem ke dni `$today`, nebo `null`, když doklad otevřený není. */
    public static function claim(Document $document, LocalDate $today): ?InvoiceReminderClaim
    {
        $balance = DocumentBilling::balances([$document], $today)[$document->id];

        return $balance['state']->isOpen() ? InvoiceReminderClaim::of(IssuedPayment::of($document), $balance['outstanding']) : null;
    }
}
