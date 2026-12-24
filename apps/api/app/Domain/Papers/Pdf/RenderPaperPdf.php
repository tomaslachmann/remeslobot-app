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
use App\Domain\Papers\Paper;
use App\Domain\Papers\Papers;
use App\Domain\People\PersonMerge;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Subjects\Job\JobSubject;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Proposals\Types\Notice\NoticeType;
use App\Domain\Rooms\RoomCustomer;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Render PDF jedné verze dokumentu ve frontě `default` (#2286) stejným společným krokem jako doklady, nabídky a protokoly
 * ({@see StoreRenderedPdf}). Posílá ho konzument založení a úpravy ({@see RenderWrittenPapers}); zápis dokumentu na něj
 * nečeká. Vykreslí se jen poslední verze nezahozeného dokumentu ({@see PaperPdf}), takže rychlé úpravy za sebou nerenderují
 * verze, které už nikdo neotevře.
 *
 * Opakování nic nezdvojí. Když pokusy dojdou, řemeslník dostane oznámení. V nočním okně údržby kontroly virů počká, selhání zopakuje; když pokusy dojdou, zapíše
 * {@see self::failed()} chybu do logu a událost `paper.pdf_render_failed` k ručnímu ověření.
 * Obnova: job je idempotentní, jde pustit znovu (`php artisan queue:retry <uuid>`).
 */
final class RenderPaperPdf implements PdfRenderTarget, ShouldQueue
{
    use Queueable;

    /** Řemeslníkovi v oznámení i při pokusu PDF otevřít (#2286). */
    public const string NOTICE = 'PDF dokumentu se nepodařilo vytvořit. Dokument je uložený, jen k němu zatím není PDF; dáme to do pořádku.';

    public int $maxExceptions = 3;

    // Odklad v okně údržby (`release`) se do výjimek nepočítá, proto je `tries` vyšší.
    public int $tries = 10;

    /** @var list<int> */
    public array $backoff = [60, 300];

    public function __construct(public string $companyId, public string $paperId, public int $number) {}

    /** @throws RenderFailed|Rejection */
    public function handle(StoreRenderedPdf $store): void
    {
        $wait = $store->run($this);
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
        return app(PaperPdf::class)->source($this->companyId, $this->paperId, $this->number);
    }

    public function storedAs(): array
    {
        return [PaperSubject::NAME, $this->paperId, PaperPdfRetention::NAME];
    }

    public function recordRender(string $fileId, string $sha256, string $templateVersion, string $rendererVersion): Action
    {
        return new RecordPaperRender($this->paperId, $this->number, $fileId, $sha256, $templateVersion, $rendererVersion);
    }

    public function recordKey(): string
    {
        return "paper_render:{$this->paperId}:{$this->number}";
    }

    public function recordFailure(int $attempts, string $kind): Action
    {
        return new RecordPaperRenderFailure($this->paperId, $this->number, $attempts, $kind);
    }

    /**
     * Oznámení u zakázky dokumentu, u dokumentu bez zakázky v místnosti jeho člověka (jako u dokladu), na verzi jedno.
     * `null`, když dokument mezitím zmizel nebo má novější verzi, když PDF přece vzniklo, nebo když člověk místnost
     * nemá: selhání pak zůstává v logu, v události a u tlačítka PDF.
     */
    public function failureNotice(array $failure): ?RaiseProposal
    {
        $paper = Papers::kept()->find($this->paperId);
        $version = $paper instanceof Paper ? $paper->latestVersion() : null;
        if ($version === null || $version->number !== $this->number || PaperRenders::pdfOf($version->id) !== null) {
            return null;
        }
        $roomId = $paper->job_id === null && $paper->person_id !== null ? RoomCustomer::roomIdOfPerson(PersonMerge::currentId($paper->person_id)) : null;
        $subject = match (true) {
            $paper->job_id !== null => [JobSubject::NAME, $paper->job_id],
            $roomId !== null => [RoomSubject::NAME, $roomId],
            default => null,
        };

        return $subject === null ? null
            : new RaiseProposal(NoticeType::NAME, $subject[0], $subject[1], ['text' => self::NOTICE], "paper-pdf-failed:{$this->paperId}:{$this->number}");
    }

    public function failureLog(): array
    {
        return ['PDF dokumentu nevzniklo ani po všech pokusech.', ['paper_id' => $this->paperId]];
    }
}
