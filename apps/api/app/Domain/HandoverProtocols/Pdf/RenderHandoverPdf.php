<?php

namespace App\Domain\HandoverProtocols\Pdf;

use App\Domain\Actions\Action;
use App\Domain\Actions\Rejection;
use App\Domain\Documents\Pdf\PdfSource;
use App\Domain\Documents\Pdf\RenderFailed;
use App\Domain\Documents\Rendering\PdfRenderTarget;
use App\Domain\Documents\Rendering\RenderFailures;
use App\Domain\Documents\Rendering\StoreRenderedPdf;
use App\Domain\Files\Subjects\Job\JobSubject as JobFileSubject;
use App\Domain\HandoverProtocols\Actions\RecordHandoverRender;
use App\Domain\HandoverProtocols\Actions\RecordHandoverRenderFailure;
use App\Domain\HandoverProtocols\Files\Retention\HandoverPdfRetention;
use App\Domain\HandoverProtocols\HandoverProtocol;
use App\Domain\HandoverProtocols\Messages\SendSignedHandoverProtocols;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Informing\About;
use App\Domain\Proposals\Subjects\Job\JobSubject;
use App\Domain\Proposals\Types\Notice\NoticeType;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Render PDF podepsaného předávacího protokolu ve frontě `default` (#1952) stávajícím renderem dokladů (port
 * `PdfRenderer`, jako `RenderDocumentPdf` z #1452). Po podpisu ho pošle konzument události `handover_protocol.signed`
 * ({@see RenderSignedHandoverProtocols}) jedním voláním {@see self::request()}.
 *
 * Render, uložení a záznam jsou společný krok s doklady ({@see StoreRenderedPdf}): soubor se uloží přes modul Files
 * mimo transakci jako soubor zakázky protokolu, pak akce zapíše řádek `handover_protocol_renders` a událost.
 * Opakování nic nezdvojí: protokol s PDF i nepodepsaný job přeskočí. V nočním okně údržby kontroly virů počká;
 * selhání renderu zopakuje. Když pokusy dojdou, {@see self::failed()} zapíše chybu do logu, událost
 * `handover_protocol.pdf_render_failed` k ručnímu ověření a řemeslník dostane oznámení u zakázky.
 * Obnova: job je idempotentní, jde pustit znovu (`php artisan queue:retry <uuid>` nebo `RenderHandoverPdf::request`).
 */
final class RenderHandoverPdf implements PdfRenderTarget, ShouldQueue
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
    public function handle(StoreRenderedPdf $store): void
    {
        $wait = $store->run($this);
        if ($wait !== null) {
            $this->release($wait);
        }
    }

    /** Pokusy došly: stopa v logu, událost k ručnímu ověření a oznámení řemeslníkovi u zakázky ({@see RenderFailures}). */
    public function failed(?Throwable $exception): void
    {
        app(RenderFailures::class)->record($this, $this->attempts(), $exception);
    }

    public function renderCompanyId(): string
    {
        return $this->companyId;
    }

    /** Zdroj PDF, nebo `null`, když protokol není podepsaný nebo už PDF má. */
    public function source(): ?PdfSource
    {
        return app(HandoverPdf::class)->source($this->companyId, $this->protocolId);
    }

    /** PDF je soubor zakázky protokolu. */
    public function storedAs(): array
    {
        $jobId = CompanyContext::run($this->companyId, fn (): string => HandoverProtocol::query()->findOrFail($this->protocolId)->job_id);

        return [(new JobFileSubject)->name(), $jobId, HandoverPdfRetention::NAME];
    }

    public function recordRender(string $fileId, string $sha256, string $templateVersion, string $rendererVersion): Action
    {
        return new RecordHandoverRender($this->protocolId, $fileId, $sha256, $templateVersion, $rendererVersion);
    }

    public function recordKey(): string
    {
        return 'handover_render:'.$this->protocolId;
    }

    public function recordFailure(int $attempts, string $kind): Action
    {
        return new RecordHandoverRenderFailure($this->protocolId, $attempts, $kind);
    }

    /** Podepsaný protokol jde zákazníkovi až s hotovým PDF ({@see SendSignedHandoverProtocols}), čeká na něj tedy vždy. */
    public function awaited(): bool
    {
        return true;
    }

    /** Oznámení u zakázky protokolu; `null`, když PDF mezitím vzniklo. */
    public function failureNotice(array $failure, bool $awaited): ?RaiseProposal
    {
        $jobId = $failure['job_id'] ?? null;

        return is_string($jobId) ? new RaiseProposal(NoticeType::NAME, JobSubject::NAME, $jobId, ['text' => self::NOTICE], RenderFailures::key("handover-pdf-failed:{$this->protocolId}", $awaited), about: RenderFailures::about($awaited, About::noArea())) : null;
    }

    public function failureLog(): array
    {
        return ['PDF podepsaného předávacího protokolu nevzniklo ani po všech pokusech.', ['protocol_id' => $this->protocolId]];
    }
}
