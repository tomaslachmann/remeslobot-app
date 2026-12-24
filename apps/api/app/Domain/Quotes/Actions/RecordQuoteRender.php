<?php

namespace App\Domain\Quotes\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\Ceiling\ConcernsNoCustomer;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Actions\Risk\WithoutArea;
use App\Domain\Documents\Rendering\StoreRenderedPdf;
use App\Domain\Files\Subjects\Job\JobSubject;
use App\Domain\People\Merge\UnmergedPerson;
use App\Domain\Quotes\Events\QuotePdfRendered;
use App\Domain\Quotes\Pdf\QuoteRenders;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Záznam renderu PDF odeslané verze nabídky (#2008, vzor `RecordHandoverRender` z #1952): uložený soubor, jeho otisk
 * a čím vznikl. Zapisuje jen systém (job renderu) a jen soubor zakázky nabídky s otiskem jeho obsahu. Neodeslaná
 * verze PDF nemá. Verze má nejvýš jeden render: druhý zápis vrátí ten první a událost `quote.pdf_rendered` nezdvojí.
 * Vrací záznam, který platí.
 */
final readonly class RecordQuoteRender implements Action, ConcernsNoCustomer, ConfirmUntilGranted, WithoutArea
{
    public const string NOT_SENT = 'quote_revision_not_sent';

    public function __construct(
        public string $revisionId,
        public string $fileId,
        public string $sha256,
        public string $templateVersion,
        public string $rendererVersion,
    ) {}

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        if ($context->actor->kind !== ActorKind::System) {
            throw new Rejection('system_required', 'PDF nabídky zapisuje jen systém po vyrenderování.');
        }
        [$quote, $revision] = QuoteRenders::lock($this->revisionId) ?? throw self::erased();
        if ($revision->sent_at === null) {
            throw new Rejection(self::NOT_SENT, 'PDF má jen odeslaná verze nabídky.');
        }
        if (QuoteRenders::erased($revision)) {
            throw self::erased();
        }
        StoreRenderedPdf::assertStored($this->fileId, $this->sha256, (new JobSubject)->name(), $quote->job_id, 'Soubor PDF nepatří zakázce nabídky nebo nesedí jeho otisk.');
        $renderId = (string) Str::uuid7();
        $inserted = DB::table('quote_renders')->insertOrIgnore([
            'id' => $renderId,
            'company_id' => $context->companyId(),
            'revision_id' => $revision->id,
            'file_id' => $this->fileId,
            'sha256' => $this->sha256,
            'template_version' => $this->templateVersion,
            'renderer_version' => $this->rendererVersion,
            'rendered_at' => now(),
        ]);
        if ($inserted === 1) {
            $context->record(QuotePdfRendered::class, $quote->id, ['job_id' => $quote->job_id, 'revision_id' => $revision->id, 'file_id' => $this->fileId, 'render_id' => $renderId]);
        }
        $render = DB::table('quote_renders')->where('revision_id', $revision->id)->first(['id', 'file_id']);

        return ['quote_id' => $quote->id, 'revision_id' => $revision->id, 'render_id' => $render?->id, 'file_id' => $render?->file_id];
    }

    /** Výmaz zákazníka nabídku smazal, nebo z ní nechal jen PDF verze, která je podkladem. */
    private static function erased(): Rejection
    {
        return new Rejection(UnmergedPerson::ERASED, 'Údaje zákazníka jsou vymazané, PDF jeho nabídky se neuloží.');
    }
}
