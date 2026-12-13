<?php

namespace App\Domain\CustomerPortal\Quotes;

use App\Domain\Actions\Actor;
use App\Domain\CustomerPortal\Pdf\PortalPdf;
use App\Domain\CustomerPortal\PortalLink;
use App\Domain\Documents\Rendering\RenderedPdfFile;
use App\Domain\Quotes\Pdf\RenderedQuotePdf;
use App\Domain\Quotes\QuoteRevision;
use App\Domain\Quotes\SentQuotes;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Str;

/**
 * PDF nabídek v portálu (#2009): zákazník dostane PDF jen té verze, kterou stránka jeho odkazu ukazuje, tedy poslední
 * odeslané verze nabídky své zakázky; starší verze, koncept, nabídka jiné zakázky, i téhož zákazníka, nebo jiné firmy
 * a odkaz na člověka (bez zakázky) dají totéž co PDF, které ještě není. Identifikátorem je ID verze. PDF se za odkaz
 * čte za systém firmy ({@see RenderedQuotePdf}), stejně jako PDF dokladu (#278) a protokolu (#1579); který soubor
 * smí zákazník dostat, hlídá tahle třída.
 */
final readonly class PortalQuotePdfs implements PortalPdf
{
    public function __construct(private RenderedQuotePdf $pdf) {}

    public function pdf(PortalLink $link, string $id): ?RenderedPdfFile
    {
        $id = strtolower($id);
        $shown = Str::isUuid($id) && CompanyContext::run($link->company_id, fn (): bool => $link->withJob(
            fn (string $jobId): bool => array_key_exists($id, array_flip(array_map(
                fn (QuoteRevision $revision): string => $revision->id,
                SentQuotes::latestOf(SentQuotes::ofJob($jobId)),
            ))),
            fn (): bool => false,
        ));

        return $shown ? $this->pdf->read(Actor::system($link->company_id), $id) : null;
    }
}
