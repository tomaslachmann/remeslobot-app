<?php

namespace App\Domain\Quotes\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\Ceiling\ConcernsNoCustomer;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Actions\Risk\WithoutArea;
use App\Domain\Documents\Rendering\RenderFailures;
use App\Domain\Events\EventLog;
use App\Domain\Quotes\Events\QuotePdfRenderFailed;
use App\Domain\Quotes\Quote;
use App\Domain\Quotes\QuoteRevision;
use Illuminate\Support\Facades\DB;

/**
 * Záznam, že PDF odeslané verze nabídky nevzniklo ani po všech pokusech (#2008, vzor `RecordHandoverRenderFailure`
 * z #1952): událost `quote.pdf_render_failed` pro ruční ověření. Zapisuje jen systém (job renderu). Verze s hotovým
 * renderem ani verze, která selhání už má, druhou událost nedostane. Vrací zakázku nabídky, když PDF chybí, jinak
 * `job_id` null.
 */
final readonly class RecordQuoteRenderFailure implements Action, ConcernsNoCustomer, ConfirmUntilGranted, WithoutArea
{
    /** @param  string  $exception  druh výjimky bez textu ({@see RenderFailures::kind()}) */
    public function __construct(public string $revisionId, public int $attempts, public string $exception) {}

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        if ($context->actor->kind !== ActorKind::System) {
            throw new Rejection('system_required', 'Selhání renderu PDF zapisuje jen systém.');
        }
        $revision = QuoteRevision::query()->findOrFail($this->revisionId);
        // Zámek nabídky seřadí souběžná selhání (`queue:retry`): událost je na verzi nejvýš jedna.
        $quote = LockedAggregate::find(Quote::class, $revision->quote_id);
        if (DB::table('quote_renders')->where('revision_id', $revision->id)->exists()) {
            return ['quote_id' => $quote->id, 'revision_id' => $revision->id, 'job_id' => null];
        }
        if (app(EventLog::class)->matching(QuotePdfRenderFailed::class, ['revision_id' => $revision->id], $quote->id, 1) === []) {
            $context->record(QuotePdfRenderFailed::class, $quote->id, [
                'job_id' => $quote->job_id, 'revision_id' => $revision->id, 'attempts' => $this->attempts, 'exception' => $this->exception,
            ]);
        }

        return ['quote_id' => $quote->id, 'revision_id' => $revision->id, 'job_id' => $quote->job_id];
    }
}
