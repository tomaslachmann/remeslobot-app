<?php

namespace App\Domain\Documents\Rendering;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Documents\Actions\RecordDocumentRender;
use App\Domain\Documents\Document;
use App\Domain\Documents\Files\Retention\DocumentRetention;
use App\Domain\Documents\Files\Subject\DocumentSubject;
use App\Domain\Documents\Pdf\PdfRenderer;
use App\Domain\Documents\Pdf\PdfSource;
use App\Domain\Documents\Pdf\RenderFailed;
use App\Domain\Documents\Printing\DocumentPdf;
use App\Domain\Files\FileRejected;
use App\Domain\Files\Files;
use App\Domain\Files\Scanning\MaintenanceWindow;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\Subjects\Job\JobSubject;
use App\Domain\Proposals\Types\Notice\NoticeType;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Render PDF jednoho vystaveného dokladu ve frontě `default` (#1452). Posílá ho konzument `document.issued`.
 * Sestavení je pro každý typ dokladu stejné ({@see DocumentPdf}). Soubor se uloží přes modul Files mimo
 * transakci, pak akce zapíše řádek `document_renders` a událost. Opakování nic nezdvojí: hotový render job
 * přeskočí, stejné PDF (render je deterministický) Files vrátí jako tentýž soubor a akce s klíčem dokladu
 * druhý řádek nezapíše. V nočním okně údržby kontroly virů počká na jeho konec; selhání renderu
 * ({@see RenderFailed}) zopakuje jako kontrola virů v modulu Files (`ScanFileObject`).
 *
 * Když pokusy dojdou, {@see self::failed()} zapíše chybu do logu a řemeslník dostane oznámení u zakázky dokladu.
 * Obnova: job jde pustit znovu bez rizika, protože je idempotentní. Buď `php artisan queue:retry <uuid>`
 * z `failed_jobs`, nebo nové `dispatch(new RenderDocumentPdf($companyId, $documentId))`. Přehrát jde i celý
 * konzument `documents.render_issued` (smazat jeho řádek v `event_consumers`): hotové rendery přeskočí.
 */
final class RenderDocumentPdf implements ShouldQueue
{
    use Queueable;

    public const string FAILED_NOTICE = 'PDF vystaveného dokladu se nepodařilo vytvořit. Doklad platí, jen k němu zatím není PDF; dáme to do pořádku.';

    public int $maxExceptions = 3;

    // Odklad v okně údržby (`release`) se do výjimek nepočítá, proto je `tries` vyšší.
    public int $tries = 10;

    /** @var list<int> */
    public array $backoff = [60, 300];

    public function __construct(public string $companyId, public string $documentId) {}

    /** @throws RenderFailed|Rejection */
    public function handle(PdfRenderer $renderer, Files $files, Actions $actions): void
    {
        if (($wait = MaintenanceWindow::secondsLeft()) !== null) {
            $this->release($wait);

            return;
        }
        $source = $this->source();
        if ($source === null) {
            return;
        }
        $pdf = $renderer->render($source);
        $stream = fopen('php://temp', 'r+b') ?: throw new RenderFailed('PDF dokladu nejde připravit k uložení.');
        try {
            fwrite($stream, $pdf);
            rewind($stream);
            $fileId = $files->storeTrusted(Actor::system($this->companyId), $stream, DocumentSubject::NAME, $this->documentId, DocumentRetention::NAME);
        } catch (FileRejected $rejected) {
            if ($rejected->reasonCode !== FileRejected::MAINTENANCE) {
                throw $rejected;
            }
            $wait = $rejected->data['retry_after'] ?? null;
            $this->release(is_int($wait) ? $wait : 60);

            return;
        } finally {
            fclose($stream);
        }
        $record = new RecordDocumentRender($this->documentId, $fileId, hash('sha256', $pdf), $source->templateVersion(), $renderer->version());
        $result = $actions->run(Actor::system($this->companyId), $record, 'document_render:'.$this->documentId);
        if (! $result->ok()) {
            throw new Rejection($result->rejectionCode('document_render_failed'), $result->reason ?? 'Render dokladu nejde zapsat.');
        }
    }

    /** Pokusy došly a doklad PDF nemá: chyba do logu (bez obsahu dokladu) a oznámení řemeslníkovi. */
    public function failed(?Throwable $exception): void
    {
        Log::error('PDF vystaveného dokladu nevzniklo ani po všech pokusech.', [
            'company_id' => $this->companyId, 'document_id' => $this->documentId, 'exception' => $exception === null ? null : $exception::class,
        ]);
        $jobId = CompanyContext::run($this->companyId, fn () => DB::table('document_renders')->where('document_id', $this->documentId)->exists()
            ? null : Document::query()->whereKey($this->documentId)->value('job_id'));
        if (! is_string($jobId)) {
            return;
        }
        $notice = new RaiseProposal(NoticeType::NAME, JobSubject::NAME, $jobId, ['text' => self::FAILED_NOTICE], "document-pdf-failed:{$this->documentId}");
        $result = app(Proposals::class)->raise(Actor::system($this->companyId), $notice);
        if (! $result->ok()) {
            throw new RuntimeException("Oznámení o chybějícím PDF dokladu nejde založit: {$result->reason}");
        }
    }

    /** Zdroj PDF, nebo `null`, když doklad není vystavený nebo už PDF má. */
    private function source(): ?PdfSource
    {
        return CompanyContext::run($this->companyId, function (): ?PdfSource {
            $document = Document::query()->find($this->documentId);
            if (! $document instanceof Document || $document->state !== Document::ISSUED) {
                return null;
            }

            return DB::table('document_renders')->where('document_id', $document->id)->exists() ? null : DocumentPdf::source($document);
        });
    }
}
