<?php

namespace App\Domain\Documents\Pdf;

use App\Domain\Documents\DocumentsServiceProvider;
use App\Support\Registry\Named;

/**
 * Port renderu PDF/A-3 dokladu (#272, #1448). Každý adaptér je modul v podsložce `Pdf`
 * registrovaný pod {@see DocumentsServiceProvider::PDF_RENDERERS}; vybírá se jménem v
 * `documents.pdf.renderer`. Stejný zdroj dá vždy stejné bajty: čas vzniku PDF je součástí zdroje.
 */
interface PdfRenderer extends Named
{
    /**
     * Bajty PDF ze šablony, dat a příloh zdroje.
     *
     * @throws RenderFailed šablona nejde vyrenderovat nebo render nedoběhl včas
     */
    public function render(PdfSource $source): string;

    /**
     * Verze rendereru pro záznam renderu dokladu (#1452): s otiskem šablony ({@see PdfSource::templateVersion()})
     * říká, čím PDF vzniklo.
     *
     * @throws RenderFailed verzi nejde zjistit
     */
    public function version(): string;
}
