<?php

namespace App\Domain\CustomerPortal\Documents;

use App\Domain\Actions\Actor;
use App\Domain\Company\Company;
use App\Domain\CustomerPortal\Page\PortalDocument;
use App\Domain\CustomerPortal\PortalLink;
use App\Domain\Documents\Billing\DocumentBilling;
use App\Domain\Documents\Document;
use App\Domain\Documents\Rendering\RenderedPdf;
use App\Domain\Documents\Rendering\RenderedPdfFile;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Str;

/**
 * Doklady v portálu (#278): zákazník vidí jen vystavené doklady svého odkazu (faktury i dobropisy), nikdy koncept ani
 * doklad jiné zakázky, jiného člověka nebo firmy. Které to jsou, říká odkaz ({@see PortalLink::issuedDocuments()}):
 * odkaz zakázky ukáže doklady zakázky, odkaz na člověka jen jeho doklady bez zakázky (ADR 0002, #1881). Zakázka,
 * člověk i firma jsou jen z odkazu.
 *
 * PDF se za odkaz čte za systém firmy ({@see RenderedPdf}, `Files::read`): uživatel firmy to není, a který soubor smí
 * zákazník dostat, hlídá tahle třída. Hádané ID dokladu jiné zakázky dá totéž co PDF, které ještě není.
 */
final readonly class PortalDocuments
{
    public function __construct(private RenderedPdf $pdf) {}

    /**
     * ID vystavených dokladů zakázky ({@see DocumentBilling::issuedForJobs()}): co stránka ukazuje. Volá se v kontextu firmy.
     *
     * @return list<string>
     */
    public static function idsOfJob(string $jobId): array
    {
        return self::ids(DocumentBilling::issuedForJobs([$jobId]));
    }

    /**
     * ID vystavených dokladů, které ukazuje stránka odkazu `$link` ({@see PortalLink::issuedDocuments()}). Volá se
     * v kontextu firmy.
     *
     * @return list<string>
     */
    public static function idsOf(PortalLink $link): array
    {
        return self::ids($link->issuedDocuments());
    }

    /**
     * Doklady na stránce odkazu se stavem úhrady z jednoho čtení ({@see DocumentBilling::balances()}), přijatými
     * platbami ({@see DocumentBilling::allocated()}) a hotovým PDF ({@see RenderedPdf::ready()}). Volá se
     * v kontextu firmy odkazu.
     *
     * @return list<PortalDocument>
     */
    public static function page(PortalLink $link, Company $company): array
    {
        $documents = $link->issuedDocuments();
        if ($documents === []) {
            return [];
        }
        $ids = self::ids($documents);
        $rendered = RenderedPdf::ready($ids);
        $balances = DocumentBilling::balances($documents, $company->today());
        $allocated = DocumentBilling::allocated($ids);

        return array_map(fn (Document $document) => PortalDocument::of($document, $balances[$document->id], $allocated[$document->id] ?? 0, in_array($document->id, $rendered, true)), $documents);
    }

    /** PDF dokladu, který stránka odkazu ukazuje, nebo `null` (doklad tam není, nebo PDF ještě není hotové). */
    public function pdf(PortalLink $link, string $documentId): ?RenderedPdfFile
    {
        $id = strtolower($documentId);
        $shown = Str::isUuid($id) && CompanyContext::run($link->company_id, fn (): bool => in_array($id, self::idsOf($link), true));

        return $shown ? $this->pdf->read(Actor::system($link->company_id), $id) : null;
    }

    /**
     * @param  list<Document>  $documents
     * @return list<string>
     */
    private static function ids(array $documents): array
    {
        return array_map(fn (Document $document): string => $document->id, $documents);
    }
}
