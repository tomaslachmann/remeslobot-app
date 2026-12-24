<?php

namespace App\Domain\Papers\Pdf;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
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
 * PDF, zahozený i cizí jsou stejně „nenalezeno“; verze, které došly pokusy o PDF, to řekne ({@see self::FAILED}).
 */
final readonly class RenderedPaperPdf
{
    public const string FAILED = 'paper_pdf_failed';

    public function __construct(private Files $files) {}

    /**
     * `null`, když PDF není (zatím) k přečtení.
     *
     * @throws Rejection PDF téhle verze se nepodařilo vytvořit
     */
    public function read(Actor $reader, string $paperId): ?RenderedPdfFile
    {
        $company = $reader->companyId;
        $fileId = $company === null || ! Str::isUuid($paperId) ? null : CompanyContext::run($company, function () use ($paperId): ?string {
            $paper = Papers::kept()->find($paperId);

            if (! $paper instanceof Paper) {
                return null;
            }
            $version = $paper->latestVersion();
            $fileId = PaperRenders::pdfOf($version->id);
            if ($fileId === null && PaperRenders::failed($paper->id, $version->number)) {
                throw new Rejection(self::FAILED, RenderPaperPdf::NOTICE);
            }

            return $fileId;
        });

        return $fileId === null ? null
            : StoredPdf::open($this->files, $reader, $fileId, PaperSubject::NAME, $paperId, 'dokument-'.strtolower($paperId).'.pdf');
    }
}
