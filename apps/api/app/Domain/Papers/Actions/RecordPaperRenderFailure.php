<?php

namespace App\Domain\Papers\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\Ceiling\ConcernsNoCustomer;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Actions\Risk\WithoutArea;
use App\Domain\Documents\Rendering\RenderFailures;
use App\Domain\Events\EventLog;
use App\Domain\Papers\Events\PaperPdfRenderFailed;
use App\Domain\Papers\Pdf\PaperRenders;

/**
 * Záznam, že soubor verze dokumentu ve formátu `$format` nevznikl ani po všech pokusech (#2286, vzor
 * `RecordQuoteRenderFailure` z #2008): událost `paper.pdf_render_failed` pro ruční ověření. Zapisuje jen systém (job
 * renderu). Verze, která soubor v tom formátu má, nebo jeho selhání už zapsala, ani dokument smazaný výmazem člověka
 * událost nedostane.
 */
final readonly class RecordPaperRenderFailure implements Action, ConcernsNoCustomer, ConfirmUntilGranted, WithoutArea
{
    /** @param  string  $exception  druh výjimky bez textu ({@see RenderFailures::kind()}) */
    public function __construct(public string $paperId, public int $number, public int $attempts, public string $exception, public string $format = PaperRenders::PDF) {}

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        if ($context->actor->kind !== ActorKind::System) {
            throw new Rejection('system_required', 'Selhání renderu zapisuje jen systém.');
        }
        // Zámek dokumentu seřadí souběžná selhání (`queue:retry`): událost je na verzi a formát nejvýš jedna.
        $locked = PaperRenders::lock($this->paperId, $this->number);
        if ($locked !== null && PaperRenders::fileOf($locked[1]->id, $this->format) === null
            && app(EventLog::class)->matching(PaperPdfRenderFailed::class, ['number' => (string) $this->number, 'format' => $this->format], $this->paperId, 1) === []) {
            $locked[0]->recorded($context, PaperPdfRenderFailed::class, ['number' => $this->number, 'attempts' => $this->attempts, 'exception' => $this->exception, 'format' => $this->format]);
        }

        return ['paper_id' => $this->paperId, 'number' => $this->number];
    }
}
