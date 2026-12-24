<?php

namespace App\Domain\Papers\Pdf;

use App\Domain\Actions\Actor;
use App\Domain\Documents\Rendering\RenderedPdfFile;
use App\Domain\Documents\Rendering\StoredPdf;
use App\Domain\Files\Files;
use App\Domain\Papers\Files\Subject\PaperSubject;
use App\Domain\Papers\Paper;
use App\Domain\Papers\Papers;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Str;

/**
 * Uložené PDF poslední verze dokumentu (#2286, společné čtení {@see StoredPdf}). Při čtení se nic nerenderuje. Po úpravě
 * se PDF předchozí verze už nevydá, i když nové ještě není hotové: řemeslník by ho měl za aktuální. Dokument bez hotového
 * PDF, zahozený i cizí jsou stejně „nenalezeno“.
 */
final readonly class RenderedPaperPdf
{
    public function __construct(private Files $files) {}

    /** `null`, když PDF není (zatím) k přečtení. */
    public function read(Actor $reader, string $paperId): ?RenderedPdfFile
    {
        $company = $reader->companyId;
        $fileId = $company === null || ! Str::isUuid($paperId) ? null : CompanyContext::run($company, function () use ($paperId): ?string {
            $paper = Papers::kept()->find($paperId);

            return $paper instanceof Paper ? PaperRenders::pdfOf($paper->latestVersion()->id) : null;
        });

        return $fileId === null ? null
            : StoredPdf::open($this->files, $reader, $fileId, PaperSubject::NAME, $paperId, 'dokument-'.strtolower($paperId).'.pdf');
    }
}
