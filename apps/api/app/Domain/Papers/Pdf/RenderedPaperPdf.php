<?php

namespace App\Domain\Papers\Pdf;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Documents\Rendering\RenderedPdfFile;
use App\Domain\Documents\Rendering\StoredPdf;
use App\Domain\Events\EventLog;
use App\Domain\Files\Files;
use App\Domain\Papers\Events\PaperCreated;
use App\Domain\Papers\Files\Subject\PaperSubject;
use App\Domain\Papers\Paper;
use App\Domain\Papers\Papers;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Str;

/**
 * Uložené PDF poslední verze dokumentu (#2286, společné čtení {@see StoredPdf}). Při čtení se nic nerenderuje. Po úpravě
 * se PDF předchozí verze už nevydá, i když nové ještě není hotové: řemeslník by ho měl za aktuální. Dokument bez hotového
 * PDF i cizí jsou stejně „nenalezeno“; verze, které došly pokusy o PDF, to řekne ({@see self::FAILED}) a dokument, který
 * ve firmě byl a už není (zahozený, smazaný výmazem), taky ({@see self::GONE}): karta v rozhovoru po něm zůstává.
 */
final readonly class RenderedPaperPdf
{
    public const string FAILED = 'paper_pdf_failed';

    public const string GONE = 'paper_gone';

    public const string GONE_NOTICE = 'Tenhle dokument už tu není.';

    public function __construct(private Files $files) {}

    /**
     * `null`, když PDF není (zatím) k přečtení.
     *
     * @throws Rejection PDF téhle verze se nepodařilo vytvořit, nebo dokument už ve firmě není
     */
    public function read(Actor $reader, string $paperId): ?RenderedPdfFile
    {
        $company = $reader->companyId;
        $fileId = $company === null || ! Str::isUuid($paperId) ? null : CompanyContext::run($company, function () use ($paperId): ?string {
            $paper = Papers::kept()->find($paperId);

            if (! $paper instanceof Paper) {
                // Událost založení zůstává i po zahození a výmazu: odliší dokument, který byl, od cizího a neznámého.
                if (app(EventLog::class)->matching(PaperCreated::class, [], $paperId, 1) !== []) {
                    throw new Rejection(self::GONE, self::GONE_NOTICE);
                }

                return null;
            }
            $version = $paper->latestVersion();
            $fileId = PaperRenders::pdfOf($version->id);
            if ($fileId === null && PaperRenders::failed($paper->id, $version->number, PaperRenders::PDF)) {
                throw new Rejection(self::FAILED, RenderPaperPdf::NOTICE);
            }

            return $fileId;
        });

        return $fileId === null ? null
            : StoredPdf::open($this->files, $reader, $fileId, PaperSubject::NAME, $paperId, 'dokument-'.strtolower($paperId).'.pdf');
    }
}
