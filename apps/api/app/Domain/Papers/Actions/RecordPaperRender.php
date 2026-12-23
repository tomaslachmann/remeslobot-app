<?php

namespace App\Domain\Papers\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\Ceiling\ConcernsNoCustomer;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Actions\Risk\WithoutArea;
use App\Domain\Documents\Rendering\StoreRenderedPdf;
use App\Domain\Papers\Events\PaperPdfRendered;
use App\Domain\Papers\Files\Subject\PaperSubject;
use App\Domain\Papers\Pdf\PaperRenders;
use App\Domain\People\Merge\UnmergedPerson;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Záznam renderu PDF verze dokumentu (#2286, vzor `RecordQuoteRender` z #2008): uložený soubor, jeho otisk a čím vznikl.
 * Zapisuje jen systém (job renderu) a jen soubor tohoto dokumentu s otiskem jeho obsahu. Verze má nejvýš jedno PDF: druhý
 * zápis vrátí to první a událost `paper.pdf_rendered` nezdvojí. Dokument, který během renderu smazal výmaz člověka, PDF
 * nedostane (`person_erased`).
 */
final readonly class RecordPaperRender implements Action, ConcernsNoCustomer, ConfirmUntilGranted, WithoutArea
{
    public function __construct(
        public string $paperId,
        public int $number,
        public string $fileId,
        public string $sha256,
        public string $templateVersion,
        public string $rendererVersion,
    ) {}

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        if ($context->actor->kind !== ActorKind::System) {
            throw new Rejection('system_required', 'PDF dokumentu zapisuje jen systém po vyrenderování.');
        }
        [$paper, $version] = PaperRenders::lock($this->paperId, $this->number)
            ?? throw new Rejection(UnmergedPerson::ERASED, 'Údaje zákazníka jsou vymazané, PDF jeho dokumentu se neuloží.');
        StoreRenderedPdf::assertStored($this->fileId, $this->sha256, PaperSubject::NAME, $paper->id, 'Soubor PDF nepatří dokumentu nebo nesedí jeho otisk.');
        $renderId = (string) Str::uuid7();
        $inserted = DB::table(PaperRenders::TABLE)->insertOrIgnore([
            'id' => $renderId,
            'company_id' => $context->companyId(),
            'version_id' => $version->id,
            'format' => PaperRenders::PDF,
            'file_id' => $this->fileId,
            'sha256' => $this->sha256,
            'template_version' => $this->templateVersion,
            'renderer_version' => $this->rendererVersion,
            'rendered_at' => now(),
        ]);
        if ($inserted === 1) {
            $paper->recorded($context, PaperPdfRendered::class, ['number' => $version->number, 'file_id' => $this->fileId, 'render_id' => $renderId]);
        }

        return ['paper_id' => $paper->id, 'number' => $version->number, 'file_id' => PaperRenders::pdfOf($version->id)];
    }
}
