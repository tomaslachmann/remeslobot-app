<?php

namespace App\Domain\CustomerPortal\Pdf;

use App\Domain\CustomerPortal\CustomerPortalServiceProvider;
use App\Domain\CustomerPortal\PortalLink;
use App\Domain\Documents\Rendering\RenderedPdfFile;

/**
 * Druh záznamu, jehož uložené PDF stránka portálu nabízí ke stažení (doklad #278, předávací protokol #1579). Modul
 * pod {@see CustomerPortalServiceProvider::PDFS}; stránka chce PDF jedním dotazem `?pdf=<ID>` a portál se zeptá
 * každého druhu, podle druhu se nevětví. ID jsou UUID, takže záznam najde nejvýš jeden druh.
 */
interface PortalPdf
{
    /**
     * PDF záznamu `$id`, který stránka odkazu `$link` ukazuje, nebo `null` (záznam tam není, není tohoto druhu, nebo
     * PDF ještě není hotové). Čte se za systém firmy odkazu; který soubor smí zákazník dostat, hlídá modul.
     */
    public function pdf(PortalLink $link, string $id): ?RenderedPdfFile;
}
