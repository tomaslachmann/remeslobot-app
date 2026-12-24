<?php

namespace App\Domain\Papers\Pdf;

use App\Domain\Actions\Action;
use App\Domain\Actions\Rejection;
use App\Domain\Documents\Pdf\PdfSource;
use App\Domain\Documents\Pdf\RenderFailed;
use App\Domain\Documents\Rendering\PdfRenderTarget;
use App\Domain\Documents\Rendering\RenderFailures;
use App\Domain\Documents\Rendering\StoreRenderedPdf;
use App\Domain\Papers\Actions\RecordPaperRender;
use App\Domain\Papers\Actions\RecordPaperRenderFailure;
use App\Domain\Papers\Files\Retention\PaperPdfRetention;
use App\Domain\Papers\Files\Subject\PaperSubject;
use App\Domain\Papers\Formats\PaperFormats;
use App\Domain\Proposals\Actions\RaiseProposal;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Render jedné verze dokumentu do PDF, nebo do jiného formátu z registru (`$format`, #2287), ve frontě
 * `default` (#2286) stejným společným krokem jako doklady, nabídky a protokoly
 * ({@see StoreRenderedPdf}). Posílá ho konzument založení a úpravy ({@see RenderWrittenPapers}); zápis dokumentu na něj
 * nečeká. Vykreslí se jen poslední verze nezahozeného dokumentu ({@see PaperPdf}), takže rychlé úpravy za sebou nerenderují
 * verze, které už nikdo neotevře.
 *
 * Opakování nic nezdvojí. V nočním okně údržby kontroly virů počká, selhání zopakuje; když pokusy dojdou, zapíše
 * {@see self::failed()} chybu do logu a událost `paper.pdf_render_failed` k ručnímu ověření.
 * Obnova: job je idempotentní, jde pustit znovu (`php artisan queue:retry <uuid>`).
 */
final class RenderPaperPdf implements PdfRenderTarget, ShouldQueue
{
    use Queueable;

    public int $maxExceptions = 3;

    // Odklad v okně údržby (`release`) se do výjimek nepočítá, proto je `tries` vyšší.
    public int $tries = 10;

    /** @var list<int> */
    public array $backoff = [60, 300];

    public function __construct(public string $companyId, public string $paperId, public int $number, public string $format = PaperRenders::PDF) {}

    /** @throws RenderFailed|Rejection */
    public function handle(StoreRenderedPdf $store, PaperFormats $formats): void
    {
        $wait = $store->run($this, $formats->get($this->format)->render(...));
        if ($wait !== null) {
            $this->release($wait);
        }
    }

    public function failed(?Throwable $exception): void
    {
        app(RenderFailures::class)->record($this, $this->attempts(), $exception);
    }

    public function renderCompanyId(): string
    {
        return $this->companyId;
    }

    public function source(): ?PdfSource
    {
        return app(PaperPdf::class)->source($this->companyId, $this->paperId, $this->number, $this->format);
    }

    public function storedAs(): array
    {
        return [PaperSubject::NAME, $this->paperId, PaperPdfRetention::NAME];
    }

    public function recordRender(string $fileId, string $sha256, string $templateVersion, string $rendererVersion): Action
    {
        return new RecordPaperRender($this->paperId, $this->number, $fileId, $sha256, $templateVersion, $rendererVersion, $this->format);
    }

    public function recordKey(): string
    {
        return "paper_render:{$this->paperId}:{$this->number}:{$this->format}";
    }

    public function recordFailure(int $attempts, string $kind): Action
    {
        return new RecordPaperRenderFailure($this->paperId, $this->number, $attempts, $kind, $this->format);
    }

    /** Řemeslníkovi se nic nehlásí, stejně jako u nabídky (#2009): selhání je v logu a v události pro administraci. */
    public function failureNotice(array $failure): ?RaiseProposal
    {
        return null;
    }

    public function failureLog(): array
    {
        return ['Soubor dokumentu nevznikl ani po všech pokusech.', ['paper_id' => $this->paperId, 'format' => $this->format]];
    }
}
