<?php

namespace App\Domain\Quotes\Pdf;

use App\Domain\Documents\Pdf\PdfRenderer;
use App\Domain\Documents\Pdf\PdfSource;
use App\Domain\Documents\Printing\DocumentPdf;
use App\Domain\Quotes\QuoteRevision;
use LogicException;

/**
 * Zdroj PDF odeslané verze nabídky (#1457) pro stávající port {@see PdfRenderer}: šablona `resources/typst/quote`
 * (sdílené části tištěných dokumentů jako u {@see DocumentPdf}), data z {@see PrintedQuote} a čas vzniku = čas
 * odeslání verze. Bez příloh, bez QR a bez ISDOC: nabídka není daňový doklad. Volá se v kontextu firmy nabídky.
 */
final class QuotePdf
{
    /**
     * @throws LogicException když verze neodešla nebo má poškozený snímek
     */
    public static function source(QuoteRevision $revision): PdfSource
    {
        return new PdfSource(resource_path('typst/quote'), PrintedQuote::of($revision), [], PrintedQuote::createdAt($revision));
    }
}
