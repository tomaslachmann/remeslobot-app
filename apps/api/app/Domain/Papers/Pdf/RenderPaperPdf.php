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
use App\Domain\Papers\Paper;
use App\Domain\Papers\Papers;
use App\Domain\People\Merge\PersonMerge;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\TradesmanNotices;
use App\Domain\Rooms\RoomCustomer;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Render jedné verze dokumentu do PDF, nebo do jiného formátu z registru (`$format`, #2287), ve frontě `default`
 * (#2286) stejným společným krokem jako doklady, nabídky a protokoly ({@see StoreRenderedPdf}). Posílá ho konzument
 * založení a úpravy ({@see RenderWrittenPapers}); zápis dokumentu na něj nečeká. Vykreslí se jen poslední verze
 * nezahozeného dokumentu ({@see PaperPdf}), takže rychlé úpravy za sebou nerenderují verze, které už nikdo neotevře.
 *
 * Opakování nic nezdvojí. V nočním okně údržby kontroly virů počká a selhání zopakuje. Když pokusy dojdou,
 * {@see self::failed()} zapíše chybu do logu a událost `paper.pdf_render_failed` k ručnímu ověření a řemeslník
 * dostane oznámení. Nový pokus, o který řekne ({@see self::retryFailed()}), po dalším selhání oznámí znovu.
 * Obnova: job je idempotentní, jde pustit znovu (`php artisan queue:retry <uuid>`).
 */
final class RenderPaperPdf implements PdfRenderTarget, ShouldQueue
{
    use Queueable;

    /** Řemeslníkovi v oznámení i při pokusu PDF otevřít (#2286). */
    public const string NOTICE = 'PDF dokumentu se nepodařilo vytvořit. Dokument je uložený, jen k němu zatím není PDF. Řekni mi a zkusím to znovu.';

    public int $maxExceptions = 3;

    // Odklad v okně údržby (`release`) se do výjimek nepočítá, proto je `tries` vyšší.
    public int $tries = 10;

    /** @var list<int> */
    public array $backoff = [60, 300];

    /** @param  string|null  $request  žádost řemeslníka (tah), na kterou pokus odešel; `null` u renderu po zápisu verze */
    public function __construct(public string $companyId, public string $paperId, public int $number, public string $format = PaperRenders::PDF, public ?string $request = null) {}

    /**
     * Na žádost řemeslníka pošle znovu render PDF poslední verze, kterému došly pokusy; `false`, když taková není. Na
     * jednu žádost `$request` odejde jeden pokus, další volání jen vrátí `true`. Volá se v kontextu firmy.
     */
    public static function retryFailed(string $companyId, string $paperId, string $request): bool
    {
        $paper = Papers::kept()->find($paperId);
        $version = $paper instanceof Paper ? $paper->latestVersion() : null;
        if ($version === null || PaperRenders::pdfOf($version->id) !== null || ! PaperRenders::failed($paperId, $version->number, PaperRenders::PDF)) {
            return false;
        }
        // Úložiště `database` je na stejném spojení: vrácená transakce vrátí i značku, takže obnovený tah pokus pošle.
        if (Cache::add("paper-pdf-retry:{$request}:{$paperId}:{$version->number}", true, now()->addDay())) {
            dispatch(new self($companyId, $paperId, $version->number, request: $request));
        }

        return true;
    }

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

    /**
     * Oznámení u zakázky dokumentu, u dokumentu bez zakázky v místnosti jeho člověka (jako u dokladu), na verzi a formát jedno;
     * text dává formát. `null`, když ho formát nemá, dokument mezitím zmizel nebo má novější verzi, soubor přece vznikl,
     * nebo člověk místnost nemá: selhání pak zůstává v logu, v události a u tlačítka PDF. Vyžádaný pokus má oznámení vlastní; opakování
     * téže úlohy ve frontě (`queue:retry`) druhé nezaloží.
     */
    public function failureNotice(array $failure): ?RaiseProposal
    {
        $paper = Papers::kept()->find($this->paperId);
        $version = $paper instanceof Paper ? $paper->latestVersion() : null;
        $text = app(PaperFormats::class)->get($this->format)->failureText();
        if ($text === null || $version === null || $version->number !== $this->number || PaperRenders::fileOf($version->id, $this->format) !== null) {
            return null;
        }
        $roomId = $paper->job_id === null && $paper->person_id !== null ? RoomCustomer::roomIdOfPerson(PersonMerge::currentId($paper->person_id)) : null;

        return app(TradesmanNotices::class)->forJobOrRoom($paper->job_id, $roomId, $text, implode(':', array_filter(["paper-{$this->format}-failed", $this->paperId, (string) $this->number, $this->request])));
    }

    public function failureLog(): array
    {
        return ['Soubor dokumentu nevznikl ani po všech pokusech.', ['paper_id' => $this->paperId, 'format' => $this->format]];
    }
}
