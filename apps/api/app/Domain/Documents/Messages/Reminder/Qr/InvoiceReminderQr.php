<?php

namespace App\Domain\Documents\Messages\Reminder\Qr;

use App\Domain\Company\Company;
use App\Domain\Documents\Messages\Reminder\InvoiceReminderTemplate;
use App\Domain\Documents\Messages\Reminder\RemindableInvoice;
use App\Domain\Documents\Messages\Reminder\ReminderMessageKey;
use App\Domain\Documents\PaymentQr\DocumentQr;
use App\Domain\Documents\PaymentQr\QrImage;
use App\Domain\Rooms\Outbound\TemplateImages\TemplateImage;
use App\Domain\Rooms\RoomMessage;

/**
 * Platební QR v těle e-mailu s připomínkou platby faktury (#1523): na částku, která zbývá zaplatit, se stejným VS jako
 * na faktuře ({@see DocumentQr::ofOutstanding()}). Rozhodnutí zakladatele 23. 12. 2026: „Připomínka QR na zbytek, portál
 * původní“; faktura, její PDF ani QR v portálu se úhradami nemění.
 *
 * Fakturu nese klíč zprávy ({@see ReminderMessageKey}), zbytek je z téhož tvrzení jako text ({@see RemindableInvoice::claim()})
 * ve chvíli odeslání: zprávu se starou částkou těsně předtím zastaví `InvoiceStillOpenRecheck`. Obrázek nemá faktura
 * placená hotově, faktura, která už otevřená není, a klíč, ze kterého faktura nevyjde.
 */
final readonly class InvoiceReminderQr implements TemplateImage
{
    /** @param  string  $template  šablona připomínky, které obrázek patří: první, nebo další (registruje provider) */
    public function __construct(private string $template = InvoiceReminderTemplate::NAME) {}

    public function name(): string
    {
        return $this->template;
    }

    public function png(RoomMessage $message): ?string
    {
        $id = ReminderMessageKey::documentId((string) $message->idempotency_key);
        $document = $id === null ? null : RemindableInvoice::find($id);
        $claim = $document === null ? null : RemindableInvoice::claim($document, Company::current()->timezone->localDate(now()));
        $spayd = $document === null || $claim === null ? null : DocumentQr::ofOutstanding($document, $claim->outstanding);

        return $spayd === null ? null : QrImage::png($spayd);
    }

    public function label(): string
    {
        return 'QR platba';
    }
}
