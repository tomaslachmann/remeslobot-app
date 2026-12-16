<?php

namespace App\Domain\Documents\Rechecks\InvoiceStillOpen;

use App\Domain\Company\Company;
use App\Domain\Documents\Messages\Reminder\ReminderMessageKey;
use App\Domain\Documents\Messages\Reminder\RemindableInvoice;
use App\Domain\Rooms\Outbound\Rechecks\Recheck;
use App\Domain\Rooms\RoomMessage;

/**
 * Připomínka platby faktury (#53) čeká na odeslání (tiché hodiny, okno na vrácení) a faktura mezitím přestala být
 * otevřená: řemeslník zapsal platbu, nebo k ní vyšel dobropis na celou částku ({@see RemindableInvoice}). Zaplacené
 * se nepřipomíná (příběh 103), proto zpráva neodejde ani se souhlasem řemeslníka. Fakturu nese klíč zprávy
 * ({@see ReminderMessageKey}); ostatních zpráv se to netýká.
 */
final readonly class InvoiceStillOpenRecheck implements Recheck
{
    public function name(): string
    {
        return 'invoice_not_open';
    }

    /** Připomínka zaplacené faktury neplatí ani se souhlasem řemeslníka. */
    public function askOnRetry(): bool
    {
        return false;
    }

    public function stillValid(RoomMessage $message): bool
    {
        $id = ReminderMessageKey::documentId((string) $message->idempotency_key);
        if ($id === null) {
            return true;
        }
        $document = RemindableInvoice::find($id);

        return $document !== null && RemindableInvoice::open($document, Company::current()->timezone->localDate(now()));
    }
}
