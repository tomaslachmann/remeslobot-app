<?php

namespace App\Domain\Documents\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\Ceiling\ConcernsNoCustomer;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Actions\Risk\WithoutArea;
use App\Domain\Documents\Document;
use App\Domain\Documents\Events\DocumentPdfRendered;
use App\Domain\Documents\Files\Subject\DocumentSubject;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Záznam renderu PDF vystaveného dokladu (#1452): uložený soubor, jeho otisk a čím vznikl. Zapisuje jen systém
 * (job renderu) a jen soubor tohoto dokladu s otiskem jeho obsahu. Doklad má nejvýš jeden render: druhý zápis
 * (opakovaný job, znovu přehraný konzument) vrátí ten první a událost `document.pdf_rendered` nezdvojí. Vrací
 * záznam, který platí.
 */
final readonly class RecordDocumentRender implements Action, ConcernsNoCustomer, ConfirmUntilGranted, WithoutArea
{
    public function __construct(
        public string $documentId,
        public string $fileId,
        public string $sha256,
        public string $templateVersion,
        public string $rendererVersion,
    ) {}

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        if ($context->actor->kind !== ActorKind::System) {
            throw new Rejection('system_required', 'PDF dokladu zapisuje jen systém po vyrenderování.');
        }
        $document = Document::query()->findOrFail($this->documentId);
        if ($document->state !== Document::ISSUED) {
            throw new Rejection('document_not_issued', 'PDF má jen vystavený doklad.');
        }
        $this->assertFileOf($document);
        $renderId = (string) Str::uuid7();
        $inserted = DB::table('document_renders')->insertOrIgnore([
            'id' => $renderId,
            'company_id' => $context->companyId(),
            'document_id' => $document->id,
            'file_id' => $this->fileId,
            'sha256' => $this->sha256,
            'template_version' => $this->templateVersion,
            'renderer_version' => $this->rendererVersion,
            'rendered_at' => now(),
        ]);
        if ($inserted === 1) {
            $document->recorded($context, DocumentPdfRendered::class, ['file_id' => $this->fileId, 'render_id' => $renderId]);
        }
        $render = DB::table('document_renders')->where('document_id', $document->id)->first(['id', 'file_id']);

        return ['document_id' => $document->id, 'render_id' => $render?->id, 'file_id' => $render?->file_id];
    }

    /**
     * Do neměnného řádku jde jen PDF tohoto dokladu (subjekt `document`) s otiskem, který sedí s uloženým obsahem.
     *
     * @throws Rejection
     */
    private function assertFileOf(Document $document): void
    {
        $sha256 = DB::table('files')->join('file_objects', function (JoinClause $join) {
            $join->on('files.object_id', '=', 'file_objects.id')->on('files.company_id', '=', 'file_objects.company_id');
        })->where('files.id', $this->fileId)->where('files.subject_type', DocumentSubject::NAME)->where('files.subject_id', $document->id)
            ->value('file_objects.sha256');
        if (! is_string($sha256) || ! hash_equals($sha256, $this->sha256)) {
            throw new Rejection('render_file_mismatch', 'Soubor PDF nepatří tomuto dokladu nebo nesedí jeho otisk.');
        }
    }
}
