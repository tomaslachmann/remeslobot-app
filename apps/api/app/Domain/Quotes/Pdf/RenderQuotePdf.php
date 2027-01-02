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
use App\Domain\Proposals\Informing\About;
use App\Domain\Proposals\TradesmanNotices;
use App\Domain\Quotes\Actions\RecordQuoteRender;
use App\Domain\Quotes\Actions\RecordQuoteRenderFailure;
use App\Domain\Quotes\Files\Retention\QuotePdfRetention;
use App\Domain\Quotes\Messages\Sent\QuoteSentKey;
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
 * do logu a událost `quote.pdf_render_failed` k ručnímu ověření a řemeslník dostane oznámení u zakázky
 * ({@see self::failureNotice()}); nabídka platí i bez PDF.
 * Obnova: job je idempotentní, jde pustit znovu (`php artisan queue:retry <uuid>` nebo `RenderQuotePdf::request`).
 */
final class RenderQuotePdf implements PdfRenderTarget, ShouldQueue
{
    use Queueable;

    /** Text oznámení řemeslníkovi, znění jako u dokladu ({@see RenderFailures::NOTICE}). */
    public const string NOTICE = 'PDF odeslané nabídky se nepodařilo vytvořit. Nabídka platí, jen k ní zatím není PDF; dáme to do pořádku.';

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

    /** Pokusy došly: stopa v logu, událost k ručnímu ověření a oznámení řemeslníkovi ({@see RenderFailures}). */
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

    public function awaited(): bool
    {
        return QuoteSentKey::onItsWay($this->revisionId);
    }

    /**
     * Oznámení u zakázky nabídky, stejně jako u dokladu (zakladatel 31. 12. 2026, #2539: „stejné pravidlo jako u faktury“;
     * dřív „Ne, jen záznam“, #2009). `null`, když PDF mezitím vzniklo nebo nabídku smazal výmaz zákazníka.
     */
    public function failureNotice(array $failure, bool $awaited): ?RaiseProposal
    {
        $jobId = $failure['job_id'] ?? null;

        return is_string($jobId) ? app(TradesmanNotices::class)->forJobOrRoom($jobId, null, self::NOTICE, RenderFailures::key("quote-pdf-failed:{$this->revisionId}", $awaited), RenderFailures::about($awaited, About::noArea())) : null;
    }

    public function failureLog(): array
    {
        return ['PDF odeslané verze nabídky nevzniklo ani po všech pokusech.', ['revision_id' => $this->revisionId]];
    }
}
