<?php

namespace App\Domain\Documents\Messages\Issued;

use App\Domain\Documents\Document;
use App\Domain\Documents\PaymentQr\DocumentQr;
use App\Domain\Documents\PaymentQr\QrImage;
use App\Domain\Rooms\Outbound\TemplateImages\TemplateImage;
use App\Domain\Rooms\RoomMessage;

/**
 * Platební QR v těle e-mailu s vystavenou fakturou (#1595): tentýž kód jako v PDF a v portálu ({@see DocumentQr},
 * jediná funkce QR dokladu), jen jako PNG ({@see QrImage::png()}). Doklad je z klíče zprávy
 * ({@see IssuedMessageKey::documentId()}), po vystavení i při opětovném poslání; model QR nedodává.
 *
 * Faktura je neměnná a platby se jí netýkají (rozhodnutí zakladatele 4. 12. 2026): QR nese vždy celou částku
 * k úhradě, ať už je na fakturu cokoli zaplaceno. Doklad, který QR platbu nemá ani v PDF (hotovost, nulová částka),
 * ji nemá ani tady; stejně tak když doklad z klíče nevyjde (cizí klíč, doklad jiné firmy, doklad není vystavený).
 */
final readonly class InvoiceIssuedQr implements TemplateImage
{
    public function name(): string
    {
        return InvoiceIssuedTemplate::NAME;
    }

    public function png(RoomMessage $message): ?string
    {
        $id = $message->idempotency_key === null ? null : IssuedMessageKey::documentId($message->idempotency_key);
        $document = $id === null ? null : Document::query()->where('state', Document::ISSUED)->find($id);
        $spayd = $document === null ? null : DocumentQr::of($document);

        return $spayd === null ? null : QrImage::png($spayd);
    }

    public function label(): string
    {
        return 'QR platba';
    }
}
