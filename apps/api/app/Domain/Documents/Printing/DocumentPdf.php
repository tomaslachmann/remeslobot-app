<?php

namespace App\Domain\Documents\Printing;

use App\Domain\Documents\Document;
use App\Domain\Documents\Isdoc\IsdocWriter;
use App\Domain\Documents\PaymentQr\DocumentQr;
use App\Domain\Documents\PaymentQr\QrImage;
use App\Domain\Documents\Pdf\PdfSource;
use LogicException;

/**
 * Zdroj PDF vystaveného dokladu (#1450, ADR 0039): šablona `resources/typst/document`, data tisku
 * ({@see PrintedDocument}), QR Platba jako SVG ({@see DocumentQr}, {@see QrImage}; doklad bez QR má `qr` null),
 * ISDOC z {@see IsdocWriter} jako příloha PDF/A-3 a čas vzniku = čas vystavení. Všechno čte ze zapečetěného
 * dokladu, takže tentýž doklad dá vždy tytéž bajty. Volá se v kontextu firmy dokladu; render je port `PdfRenderer`.
 */
final class DocumentPdf
{
    /**
     * @throws LogicException když doklad není vystavený nebo má poškozený snímek
     */
    public static function source(Document $document): PdfSource
    {
        $printed = PrintedDocument::of($document);
        $issuedAt = $document->issued_at ?? throw new LogicException('Vystavený doklad nemá čas vystavení.');
        $spayd = DocumentQr::of($document);
        $isdoc = $printed['number'].'.isdoc';

        return new PdfSource(
            resource_path('typst/document'),
            [...$printed, 'qr' => $spayd === null ? null : QrImage::svg($spayd), 'isdoc' => $isdoc],
            [$isdoc => IsdocWriter::write($document)],
            $issuedAt->toDateTimeImmutable(),
        );
    }
}
