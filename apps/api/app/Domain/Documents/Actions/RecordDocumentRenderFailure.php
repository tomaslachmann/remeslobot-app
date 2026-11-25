<?php

namespace App\Domain\Documents\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\Ceiling\ConcernsNoCustomer;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Documents\Document;
use App\Domain\Documents\Events\DocumentPdfRenderFailed;
use Illuminate\Support\Facades\DB;

/**
 * Záznam, že PDF vystaveného dokladu nevzniklo ani po všech pokusech (#1452): událost `document.pdf_render_failed`
 * v logu firmy pro ruční kontrolu. Zapisuje jen systém (job renderu). Doklad s hotovým renderem ani doklad, který
 * selhání už má, druhou událost nedostane. Vrací zakázku dokladu, když PDF chybí, jinak `job_id` null.
 */
final readonly class RecordDocumentRenderFailure implements Action, ConcernsNoCustomer, ConfirmUntilGranted
{
    /** @param  string  $exception  druh výjimky bez textu (`render_failed`) */
    public function __construct(public string $documentId, public int $attempts, public string $exception) {}

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        if ($context->actor->kind !== ActorKind::System) {
            throw new Rejection('system_required', 'Selhání renderu PDF zapisuje jen systém.');
        }
        $document = Document::query()->find($this->documentId);
        if (! $document instanceof Document || DB::table('document_renders')->where('document_id', $document->id)->exists()) {
            return ['document_id' => $this->documentId, 'job_id' => null];
        }
        $recorded = DB::table('domain_events')->where('aggregate_id', $document->id)->where('type', 'document.pdf_render_failed')->exists();
        if (! $recorded) {
            $document->recorded($context, DocumentPdfRenderFailed::class, ['attempts' => $this->attempts, 'exception' => $this->exception]);
        }

        return ['document_id' => $document->id, 'job_id' => $document->job_id];
    }
}
