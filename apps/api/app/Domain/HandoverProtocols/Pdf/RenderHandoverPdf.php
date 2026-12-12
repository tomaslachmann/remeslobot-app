<?php

namespace App\Domain\HandoverProtocols\Pdf;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Documents\Pdf\PdfRenderer;
use App\Domain\Documents\Pdf\RenderFailed;
use App\Domain\Documents\Rendering\RenderFailures;
use App\Domain\Files\FileRejected;
use App\Domain\Files\Files;
use App\Domain\Files\Scanning\MaintenanceWindow;
use App\Domain\Files\Subjects\Job\JobSubject as JobFileSubject;
use App\Domain\HandoverProtocols\Actions\RecordHandoverRender;
use App\Domain\HandoverProtocols\Actions\RecordHandoverRenderFailure;
use App\Domain\HandoverProtocols\Files\Retention\HandoverPdfRetention;
use App\Domain\HandoverProtocols\HandoverProtocol;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\Subjects\Job\JobSubject;
use App\Domain\Proposals\Types\Notice\NoticeType;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Render PDF podepsaného předávacího protokolu ve frontě `default` (#1952) stávajícím renderem dokladů (port
 * `PdfRenderer`, vzor `RenderDocumentPdf` z #1452). Podpis ho pošle jedním voláním {@see self::request()} ve své
 * transakci (fronta `database` je na stejném spojení, takže pád mezi nimi render neztratí).
 * TODO(#1951): operace podpisu protokolu po zápisu podpisu zavolá `RenderHandoverPdf::request($companyId, $protocolId)`.
 *
 * Soubor se uloží přes modul Files mimo transakci jako soubor zakázky protokolu, pak akce zapíše řádek
 * `handover_protocol_renders` a událost. Opakování nic nezdvojí: protokol s PDF i nepodepsaný job přeskočí, stejné
 * PDF Files vrátí jako tentýž soubor a akce druhý řádek nezapíše. V nočním okně údržby kontroly virů počká; selhání
 * renderu zopakuje. Když pokusy dojdou, {@see self::failed()} zapíše chybu do logu, událost
 * `handover_protocol.pdf_render_failed` k ručnímu ověření a řemeslník dostane oznámení u zakázky.
 * Obnova: job je idempotentní, jde pustit znovu (`php artisan queue:retry <uuid>` nebo `RenderHandoverPdf::request`).
 */
final class RenderHandoverPdf implements ShouldQueue
{
    use Queueable;

    public const string NOTICE = 'PDF podepsaného předávacího protokolu se nepodařilo vytvořit. Protokol platí, jen k němu zatím není PDF; dáme to do pořádku.';

    public int $maxExceptions = 3;

    // Odklad v okně údržby (`release`) se do výjimek nepočítá, proto je `tries` vyšší.
    public int $tries = 10;

    /** @var list<int> */
    public array $backoff = [60, 300];

    public function __construct(public string $companyId, public string $protocolId) {}

    /** Pošle render PDF podepsaného protokolu do fronty; nepodepsaný job přeskočí. */
    public static function request(string $companyId, string $protocolId): void
    {
        dispatch(new self($companyId, $protocolId));
    }

    /** @throws RenderFailed|Rejection */
    public function handle(PdfRenderer $renderer, Files $files, Actions $actions, HandoverPdf $pdf): void
    {
        if (($wait = MaintenanceWindow::secondsLeft()) !== null) {
            $this->release($wait);

            return;
        }
        $source = $pdf->source($this->companyId, $this->protocolId);
        if ($source === null) {
            return;
        }
        $bytes = $renderer->render($source);
        $jobId = CompanyContext::run($this->companyId, fn (): string => HandoverProtocol::query()->findOrFail($this->protocolId)->job_id);
        $stream = fopen('php://temp', 'r+b') ?: throw new RenderFailed('PDF protokolu nejde připravit k uložení.');
        try {
            fwrite($stream, $bytes);
            rewind($stream);
            $fileId = $files->storeTrusted(Actor::system($this->companyId), $stream, (new JobFileSubject)->name(), $jobId, HandoverPdfRetention::NAME);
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
        $record = new RecordHandoverRender($this->protocolId, $fileId, hash('sha256', $bytes), $source->templateVersion(), $renderer->version());
        $result = $actions->run(Actor::system($this->companyId), $record, 'handover_render:'.$this->protocolId);
        if (! $result->ok()) {
            throw new Rejection($result->rejectionCode('handover_render_failed'), $result->reason ?? 'Render protokolu nejde zapsat.');
        }
    }

    /** Pokusy došly: stopa v logu, událost k ručnímu ověření a oznámení řemeslníkovi u zakázky protokolu. */
    public function failed(?Throwable $exception): void
    {
        Log::error('PDF podepsaného předávacího protokolu nevzniklo ani po všech pokusech.', [
            'company_id' => $this->companyId, 'protocol_id' => $this->protocolId, 'attempts' => $this->attempts(), 'exception' => $exception === null ? null : $exception::class,
        ]);
        $system = Actor::system($this->companyId);
        $failure = app(Actions::class)->run($system, new RecordHandoverRenderFailure($this->protocolId, $this->attempts(), RenderFailures::kind($exception)));
        $failure->ok() || throw new RuntimeException("Selhání renderu PDF protokolu nejde zapsat: {$failure->reason}");
        $jobId = $failure->data['job_id'] ?? null;
        if (! is_string($jobId)) {
            return;
        }
        $notice = new RaiseProposal(NoticeType::NAME, JobSubject::NAME, $jobId, ['text' => self::NOTICE], "handover-pdf-failed:{$this->protocolId}");
        $result = app(Proposals::class)->raise($system, $notice);
        if (! $result->ok()) {
            throw new RuntimeException("Oznámení o chybějícím PDF protokolu nejde založit: {$result->reason}");
        }
    }
}
