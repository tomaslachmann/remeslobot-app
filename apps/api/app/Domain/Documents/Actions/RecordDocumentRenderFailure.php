<?php

namespace App\Domain\Documents\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\Ceiling\ConcernsNoCustomer;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Actions\Risk\WithoutArea;
use App\Domain\Documents\Document;
use App\Domain\Documents\Events\DocumentOwner;
use App\Domain\Documents\Events\DocumentPdfRenderFailed;
use App\Domain\Documents\Rendering\RenderFailures;
use App\Domain\Events\EventLog;
use Illuminate\Support\Facades\DB;

/**
 * Záznam, že PDF vystaveného dokladu nevzniklo ani po všech pokusech (#1452): událost `document.pdf_render_failed`
 * v logu firmy pro ruční kontrolu. Zapisuje jen systém (job renderu). Doklad s hotovým renderem ani doklad, který
 * selhání už má, druhou událost nedostane. Vrací, komu doklad patří ({@see DocumentOwner}), když PDF chybí, jinak
 * `job_id` i `person_id` null.
 */
final readonly class RecordDocumentRenderFailure implements Action, ConcernsNoCustomer, ConfirmUntilGranted, WithoutArea
{
    /** @param  string  $exception  druh výjimky bez textu ({@see RenderFailures::kind()}) */
    public function __construct(public string $documentId, public int $attempts, public string $exception) {}

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        if ($context->actor->kind !== ActorKind::System) {
            throw new Rejection('system_required', 'Selhání renderu PDF zapisuje jen systém.');
        }
        // Zámek dokladu seřadí souběžná selhání (přehraný konzument, `queue:retry`): událost je na doklad nejvýš jedna.
        $document = LockedAggregate::find(Document::class, $this->documentId);
        if (DB::table('document_renders')->where('document_id', $document->id)->exists()) {
            return ['document_id' => $document->id, 'job_id' => null, 'person_id' => null];
        }
        if (app(EventLog::class)->latest(DocumentPdfRenderFailed::class, $document->id) === null) {
            $document->recorded($context, DocumentPdfRenderFailed::class, ['attempts' => $this->attempts, 'exception' => $this->exception]);
        }

        return ['document_id' => $document->id, ...DocumentOwner::of($document)];
    }
}
