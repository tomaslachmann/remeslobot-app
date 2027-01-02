<?php

namespace App\Domain\Documents\Rendering;

use App\Domain\Actions\Action;
use App\Domain\Actions\Rejection;
use App\Domain\Documents\Actions\RecordDocumentRender;
use App\Domain\Documents\Actions\RecordDocumentRenderFailure;
use App\Domain\Documents\Document;
use App\Domain\Documents\Files\Retention\DocumentRetention;
use App\Domain\Documents\Files\Subject\DocumentSubject;
use App\Domain\Documents\Messages\Issued\IssuedMessageKey;
use App\Domain\Documents\Pdf\PdfSource;
use App\Domain\Documents\Pdf\RenderFailed;
use App\Domain\Documents\Printing\DocumentPdf;
use App\Domain\People\Merge\PersonMerge;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Informing\About;
use App\Domain\Proposals\TradesmanNotices;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Render PDF jednoho vystaveného dokladu ve frontě `default` (#1452). Posílá ho konzument `document.issued`.
 * Sestavení je pro každý typ dokladu stejné ({@see DocumentPdf}). Render, uložení a záznam jsou společný krok
 * {@see StoreRenderedPdf}: soubor se uloží přes modul Files mimo transakci, pak akce zapíše řádek
 * `document_renders` a událost; opakování nic nezdvojí. V nočním okně údržby kontroly virů počká na jeho konec;
 * selhání renderu ({@see RenderFailed}) zopakuje jako kontrola virů v modulu Files (`ScanFileObject`).
 *
 * Když pokusy dojdou, {@see self::failed()} zapíše chybu do logu, událost `document.pdf_render_failed` pro ruční
 * kontrolu a řemeslník dostane oznámení u zakázky dokladu.
 * Obnova: job jde pustit znovu bez rizika, protože je idempotentní. Buď `php artisan queue:retry <uuid>`
 * z `failed_jobs`, nebo nové `dispatch(new RenderDocumentPdf($companyId, $documentId))`. Přehrát jde i celý
 * konzument `documents.render_issued` (smazat jeho řádek v `event_consumers`): hotové rendery přeskočí.
 */
final class RenderDocumentPdf implements PdfRenderTarget, ShouldQueue
{
    use Queueable;

    public int $maxExceptions = 3;

    // Odklad v okně údržby (`release`) se do výjimek nepočítá, proto je `tries` vyšší.
    public int $tries = 10;

    /** @var list<int> */
    public array $backoff = [60, 300];

    public function __construct(public string $companyId, public string $documentId) {}

    /** @throws RenderFailed|Rejection */
    public function handle(StoreRenderedPdf $store): void
    {
        $wait = $store->run($this);
        if ($wait !== null) {
            $this->release($wait);
        }
    }

    /** Pokusy došly: stopa v logu, událost pro ruční kontrolu a oznámení řemeslníkovi ({@see RenderFailures}). */
    public function failed(?Throwable $exception): void
    {
        app(RenderFailures::class)->record($this, $this->attempts(), $exception);
    }

    public function renderCompanyId(): string
    {
        return $this->companyId;
    }

    /** Zdroj PDF, nebo `null`, když doklad není vystavený nebo už PDF má. */
    public function source(): ?PdfSource
    {
        return CompanyContext::run($this->companyId, function (): ?PdfSource {
            $document = Document::query()->find($this->documentId);
            if (! $document instanceof Document || $document->state !== Document::ISSUED) {
                return null;
            }

            return DB::table('document_renders')->where('document_id', $document->id)->exists() ? null : DocumentPdf::source($document);
        });
    }

    public function storedAs(): array
    {
        return [DocumentSubject::NAME, $this->documentId, DocumentRetention::NAME];
    }

    public function recordRender(string $fileId, string $sha256, string $templateVersion, string $rendererVersion): Action
    {
        return new RecordDocumentRender($this->documentId, $fileId, $sha256, $templateVersion, $rendererVersion);
    }

    public function recordKey(): string
    {
        return 'document_render:'.$this->documentId;
    }

    public function recordFailure(int $attempts, string $kind): Action
    {
        return new RecordDocumentRenderFailure($this->documentId, $attempts, $kind);
    }

    public function awaited(): bool
    {
        return IssuedMessageKey::onItsWay(Document::query()->findOrFail($this->documentId));
    }

    /**
     * Oznámení u zakázky dokladu, u dokladu bez zakázky v místnosti jeho člověka (#1885). `null`, když PDF mezitím
     * vzniklo (akce nevrátí ani jedno), nebo když člověk místnost nemá: selhání pak zůstává jen v logu aplikace
     * a v události pro administraci.
     */
    public function failureNotice(array $failure, bool $awaited): ?RaiseProposal
    {
        $jobId = $failure['job_id'] ?? null;
        $personId = $failure['person_id'] ?? null;
        $roomId = is_string($personId) ? RoomCustomer::roomIdOfPerson(PersonMerge::currentId($personId)) : null;

        return app(TradesmanNotices::class)->forJobOrRoom(is_string($jobId) ? $jobId : null, $roomId, RenderFailures::NOTICE, RenderFailures::key("document-pdf-failed:{$this->documentId}", $awaited), RenderFailures::about($awaited, About::noArea()));
    }

    public function failureLog(): array
    {
        return ['PDF vystaveného dokladu nevzniklo ani po všech pokusech.', ['document_id' => $this->documentId]];
    }
}
