<?php

namespace App\Domain\Documents\Rendering;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Documents\Actions\RecordDocumentRenderFailure;
use App\Domain\Documents\Pdf\RenderFailed;
use App\Domain\Files\FileRejected;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\Subjects\Job\JobSubject;
use App\Domain\Proposals\Types\Notice\NoticeType;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Render PDF dokladu, kterému došly pokusy (#1452): chyba do logu aplikace, trvalá událost
 * `document.pdf_render_failed` v logu firmy pro ruční kontrolu v administraci (zakladatel 25. 11. 2026)
 * a oznámení řemeslníkovi u zakázky dokladu. Opakování nic nezdvojí; doklad s hotovým renderem nedostane nic.
 */
final readonly class RenderFailures
{
    public const string NOTICE = 'PDF vystaveného dokladu se nepodařilo vytvořit. Doklad platí, jen k němu zatím není PDF; dáme to do pořádku.';

    public function __construct(private Actions $actions, private Proposals $proposals) {}

    public function record(string $companyId, string $documentId, int $attempts, ?Throwable $exception): void
    {
        $kind = self::kind($exception);
        Log::error('PDF vystaveného dokladu nevzniklo ani po všech pokusech.', [
            'company_id' => $companyId, 'document_id' => $documentId, 'attempts' => $attempts, 'exception' => $exception === null ? null : $exception::class,
        ]);
        $failure = $this->actions->run(Actor::system($companyId), new RecordDocumentRenderFailure($documentId, $attempts, $kind));
        $jobId = $failure->ok() ? ($failure->data['job_id'] ?? null) : throw new RuntimeException("Selhání renderu PDF nejde zapsat: {$failure->reason}");
        if (! is_string($jobId)) {
            // TODO(#1885): doklad na člověka nemá zakázku, oznámení o chybějícím PDF se zatím nezakládá.
            return;
        }
        $notice = new RaiseProposal(NoticeType::NAME, JobSubject::NAME, $jobId, ['text' => self::NOTICE], "document-pdf-failed:{$documentId}");
        $result = $this->proposals->raise(Actor::system($companyId), $notice);
        if (! $result->ok()) {
            throw new RuntimeException("Oznámení o chybějícím PDF dokladu nejde založit: {$result->reason}");
        }
    }

    /**
     * Druh výjimky pro událost: pevný kód ve tvaru schématu (`Field::code`), nikdy z názvu třídy ani textu
     * výjimky. Celá třída je jen v logu aplikace.
     */
    public static function kind(?Throwable $exception): string
    {
        return match (true) {
            $exception === null => 'unknown',
            $exception instanceof RenderFailed => 'render_failed',
            $exception instanceof FileRejected => 'file_rejected',
            default => 'other',
        };
    }
}
