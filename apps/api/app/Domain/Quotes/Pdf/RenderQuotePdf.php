<?php

namespace App\Domain\Quotes\Pdf;

use App\Domain\Actions\Action;
use App\Domain\Actions\Rejection;
use App\Domain\Documents\Pdf\PdfSource;
use App\Domain\Documents\Pdf\RenderFailed;
use App\Domain\Documents\Rendering\PdfRenderTarget;
use App\Domain\Documents\Rendering\RenderFailures;
use App\Domain\Documents\Rendering\StoreRenderedPdf;
use App\Domain\Files\Subjects\Job\JobSubject;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Quotes\Actions\RecordQuoteRender;
use App\Domain\Quotes\Actions\RecordQuoteRenderFailure;
use App\Domain\Quotes\Files\Retention\QuotePdfRetention;
use App\Domain\Quotes\Quote;
use App\Domain\Quotes\QuoteRevision;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use LogicException;
use Throwable;

/**
 * Render PDF jedné odeslané verze nabídky ve frontě `default` (#2008) stejným společným krokem jako doklady
 * (#1452) a předávací protokoly (#1952). Po odeslání ho pošle konzument události `quote.sent`
 * ({@see RenderSentQuotes}) jedním voláním {@see self::request()}; odeslání nabídky na něj nečeká.
 *
 * PDF se renderuje jednou, ze zdroje {@see QuotePdf} (položky a součty ze snímku verze, čas vzniku = čas odeslání);
 * uložené se z živých dat neobnovuje, takže neměnné je až od uložení renderu. Strany a název zakázky se čtou živě
 * při běhu jobu: zpoždění fronty (okno údržby, backoff, `queue:retry`) může dát jiné strany než v okamžiku odeslání. Render, uložení a záznam jsou
 * {@see StoreRenderedPdf}: soubor se uloží přes modul Files mimo transakci jako soubor zakázky nabídky, pak akce
 * zapíše řádek `quote_renders` a událost. Opakování nic nezdvojí: verze s PDF i neodeslaná se přeskočí. V nočním
 * okně údržby kontroly virů počká; selhání renderu zopakuje. Když pokusy dojdou, {@see self::failed()} zapíše chybu
 * do logu a událost `quote.pdf_render_failed` k ručnímu ověření; zákazník nic nedostává a řemeslníkovi se nic nehlásí
 * (nabídka platí i bez PDF).
 * Obnova: job je idempotentní, jde pustit znovu (`php artisan queue:retry <uuid>` nebo `RenderQuotePdf::request`).
 */
final class RenderQuotePdf implements PdfRenderTarget, ShouldQueue
{
    use Queueable;

    public int $maxExceptions = 3;

    // Odklad v okně údržby (`release`) se do výjimek nepočítá, proto je `tries` vyšší.
    public int $tries = 10;

    /** @var list<int> */
    public array $backoff = [60, 300];

    /** Zakázka nabídky, jak ji přečetl zdroj. */
    private ?string $jobId = null;

    public function __construct(public string $companyId, public string $revisionId) {}

    /** Pošle render PDF odeslané verze do fronty; neodeslanou verzi job přeskočí. */
    public static function request(string $companyId, string $revisionId): void
    {
        dispatch(new self($companyId, $revisionId));
    }

    /** @throws RenderFailed|Rejection */
    public function handle(StoreRenderedPdf $store): void
    {
        $wait = $store->run($this);
        if ($wait !== null) {
            $this->release($wait);
        }
    }

    /** Pokusy došly: stopa v logu a událost k ručnímu ověření ({@see RenderFailures}). */
    public function failed(?Throwable $exception): void
    {
        app(RenderFailures::class)->record($this, $this->attempts(), $exception);
    }

    public function renderCompanyId(): string
    {
        return $this->companyId;
    }

    /** Zdroj PDF, nebo `null`, když verze neodešla, už PDF má, nebo ho smazal výmaz zákazníka. */
    public function source(): ?PdfSource
    {
        return CompanyContext::run($this->companyId, function (): ?PdfSource {
            $revision = QuoteRevision::query()->find($this->revisionId);
            if (! $revision instanceof QuoteRevision || $revision->sent_at === null) {
                return null;
            }

            $this->jobId = Quote::query()->findOrFail($revision->quote_id)->job_id;

            return QuoteRenders::exists($revision->id) || QuoteRenders::erased($revision) ? null : QuotePdf::source($revision);
        });
    }

    /** PDF je soubor zakázky nabídky; zná ji {@see self::source()}, nabídku mezitím mohl smazat výmaz zákazníka (#1569). */
    public function storedAs(): array
    {
        return [(new JobSubject)->name(), $this->jobId ?? throw new LogicException('Zdroj PDF se čte před uložením.'), QuotePdfRetention::NAME];
    }

    public function recordRender(string $fileId, string $sha256, string $templateVersion, string $rendererVersion): Action
    {
        return new RecordQuoteRender($this->revisionId, $fileId, $sha256, $templateVersion, $rendererVersion);
    }

    public function recordKey(): string
    {
        return 'quote_render:'.$this->revisionId;
    }

    public function recordFailure(int $attempts, string $kind): Action
    {
        return new RecordQuoteRenderFailure($this->revisionId, $attempts, $kind);
    }

    /**
     * Řemeslníkovi se nic nehlásí: selhání je jen v logu aplikace a v události pro administraci (rozhodnutí
     * zakladatele 13. 12. 2026, #2009: „Ne, jen záznam“). Portál PDF bez renderu nenabízí ({@see RenderedQuotePdf}).
     */
    public function failureNotice(array $failure): ?RaiseProposal
    {
        return null;
    }

    public function failureLog(): array
    {
        return ['PDF odeslané verze nabídky nevzniklo ani po všech pokusech.', ['revision_id' => $this->revisionId]];
    }
}
