<?php

namespace App\Domain\Documents\Rendering;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Documents\Pdf\RenderFailed;
use App\Domain\Files\FileRejected;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Informing\About;
use App\Domain\Proposals\Informing\AlwaysAlert;
use App\Domain\Proposals\Proposals;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Render PDF, kterému došly pokusy (#1452, pro každý {@see PdfRenderTarget} od #1952): chyba do logu aplikace,
 * trvalá událost selhání v logu firmy pro ruční kontrolu v administraci (zakladatel 25. 11. 2026) a oznámení
 * řemeslníkovi tam, kam ho cíl pošle. Opakování nic nezdvojí; cíl s hotovým renderem nedostane nic.
 */
final readonly class RenderFailures
{
    /** Text oznámení u vystaveného dokladu ({@see RenderDocumentPdf::failureNotice()}). */
    public const string NOTICE = 'PDF vystaveného dokladu se nepodařilo vytvořit. Doklad platí, jen k němu zatím není PDF; dáme to do pořádku.';

    public function __construct(private Actions $actions, private Proposals $proposals) {}

    public function record(PdfRenderTarget $target, int $attempts, ?Throwable $exception): void
    {
        $companyId = $target->renderCompanyId();
        [$message, $ids] = $target->failureLog();
        Log::error($message, ['company_id' => $companyId, ...$ids, 'attempts' => $attempts, 'exception' => $exception === null ? null : $exception::class]);
        $system = Actor::system($companyId);
        $failure = $this->actions->run($system, $target->recordFailure($attempts, self::kind($exception)));
        $failure->ok() || throw new RuntimeException("Selhání renderu PDF nejde zapsat: {$failure->reason}");
        $notice = CompanyContext::run($companyId, fn (): ?RaiseProposal => $target->failureNotice($failure->data));
        if ($notice === null) {
            return;
        }
        $result = $this->proposals->raise($system, $notice);
        if (! $result->ok()) {
            throw new RuntimeException("Oznámení o chybějícím PDF nejde založit: {$result->reason}");
        }
    }

    /**
     * O čem je oznámení o chybějícím PDF. Rozhoduje dopad, ne druh dokumentu (zakladatel 31. 12. 2026, #2539): když ho
     * Bára poslala nebo má poslat zákazníkovi, úkol nedokončila a řemeslník to uslyší vždy. Soubor, na který nikdo nečeká,
     * se řídí dohodou o `$file`.
     */
    public static function about(bool $promised, About $file): About
    {
        return $promised ? About::always(AlwaysAlert::UnfinishedTask) : $file;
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
