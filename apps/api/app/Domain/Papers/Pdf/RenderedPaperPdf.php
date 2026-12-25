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
use App\Domain\Papers\Formats\PaperFormats;
use App\Domain\Papers\Paper;
use App\Domain\Papers\Papers;
use App\Domain\Papers\PaperVersion;
use App\Support\Tenancy\CompanyContext;
use Closure;
use Illuminate\Support\Str;

/**
 * Uložený soubor poslední verze dokumentu: PDF (#2286), nebo jiný formát z registru (#2287), společným čtením
 * {@see StoredPdf}. Při čtení se nic nerenderuje. Po úpravě se soubor předchozí verze už nevydá, i když nový ještě není
 * hotový: řemeslník by ho měl za aktuální. Dokument bez hotového souboru i cizí jsou stejně „nenalezeno“; verze, které
 * došly pokusy, to řekne ({@see self::failedCode()}) a dokument, který ve firmě byl a už není (zahozený, smazaný výmazem),
 * taky ({@see self::GONE}): karta v rozhovoru po něm zůstává.
 */
final readonly class RenderedPaperPdf
{
    public const string GONE = 'paper_gone';

    public const string GONE_NOTICE = 'Tenhle dokument už tu není.';

    public function __construct(private Files $files, private PaperFormats $formats) {}

    /**
     * `null`, když soubor není (zatím) k přečtení.
     *
     * @throws Rejection soubor téhle verze se nepodařilo vytvořit, nebo dokument už ve firmě není
     */
    public function read(Actor $reader, string $paperId, string $format = PaperRenders::PDF): ?RenderedPdfFile
    {
        $fileId = $this->latest($reader, $paperId, function (PaperVersion $version) use ($paperId, $format): ?string {
            $fileId = PaperRenders::fileOf($version->id, $format);
            if ($fileId === null && PaperRenders::failed($paperId, $version->number, $format) && ! RenderPaperPdf::ordered($paperId, $version->number, $format)) {
                throw new Rejection(self::failedCode($format), $this->formats->get($format)->failureText());
            }

            return $fileId;
        });

        return $fileId === null ? null
            : StoredPdf::open($this->files, $reader, $fileId, PaperSubject::NAME, $paperId, 'dokument-'.strtolower($paperId).'.'.$format);
    }

    /**
     * Soubor jedné verze (PDF, nebo jiný formát z registru) pod jménem `$name`, i když ji už nahradila novější: co zákazník
     * dostal (#2288) a co nese export (#1622). `null`, když není k přečtení. Volá se ve firmě verze.
     */
    public function ofVersion(Actor $reader, PaperVersion $version, string $name, string $format = PaperRenders::PDF): ?RenderedPdfFile
    {
        $fileId = PaperRenders::fileOf($version->id, $format);

        return $fileId === null ? null : StoredPdf::open($this->files, $reader, $fileId, PaperSubject::NAME, $version->paper_id, $name);
    }

    /**
     * Vyžádá soubor poslední verze ({@see RenderPaperPdf::order()}); `false`, když dokument ve firmě není.
     *
     * @throws Rejection dokument už ve firmě není
     */
    public function order(Actor $reader, string $paperId, string $format): bool
    {
        return $this->latest($reader, $paperId, function (PaperVersion $version, string $company) use ($format): bool {
            RenderPaperPdf::order($company, $version, $format);

            return true;
        }) ?? false;
    }

    /** `paper_pdf_failed`, `paper_docx_failed` */
    public static function failedCode(string $format): string
    {
        return "paper_{$format}_failed";
    }

    /**
     * `$use` nad poslední verzí nezahozeného dokumentu v kontextu firmy; `null`, když ve firmě nikdy nebyl.
     *
     * @template T
     *
     * @param  Closure(PaperVersion, string): T  $use
     *
     * @param-immediately-invoked-callable $use
     *
     * @return T|null
     *
     * @throws Rejection
     */
    private function latest(Actor $reader, string $paperId, Closure $use): mixed
    {
        $company = $reader->companyId;

        return $company === null || ! Str::isUuid($paperId) ? null : CompanyContext::run($company, function () use ($company, $paperId, $use): mixed {
            $paper = Papers::kept()->find($paperId);
            if ($paper instanceof Paper) {
                return $use($paper->latestVersion(), $company);
            }
            // Událost založení zůstává i po zahození a výmazu: odliší dokument, který byl, od cizího a neznámého.
            if (app(EventLog::class)->matching(PaperCreated::class, [], $paperId, 1) !== []) {
                throw new Rejection(self::GONE, self::GONE_NOTICE);
            }

            return null;
        });
    }
}
