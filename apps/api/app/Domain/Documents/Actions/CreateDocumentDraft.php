<?php

namespace App\Domain\Documents\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\FreeForUser\FreeForUser;
use App\Domain\Documents\Document;
use App\Domain\Documents\Events\DocumentDraftCreated;
use App\Domain\Documents\Types\DocumentType;
use App\Domain\Documents\Types\DocumentTypes;
use App\Domain\Jobs\Job;

/**
 * Založí koncept dokladu u zakázky. Koncept nic neposílá a nebere číslo z řady, proto je za uživatele
 * volný jako koncept nabídky; zákazník doklady nezakládá. Obsah konceptu (položky, den plnění) zapíše
 * až další akce s vystavením (#48 část B).
 *
 * Typ, který opravuje jiný doklad (dobropis), musí odkazovat na vystavený doklad opravovaného typu
 * téže zakázky; ostatní typy na nic neodkazují.
 */
final readonly class CreateDocumentDraft implements Action, CustomerNever, FreeForUser
{
    public function __construct(public string $jobId, public string $docType, public ?string $originalDocumentId = null) {}

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        $type = app(DocumentTypes::class)->find($this->docType) ?? throw new Rejection('unknown_document_type', 'Neznámý typ dokladu.');
        $job = AggregateLookup::find(Job::class, $this->jobId);
        $document = Document::query()->create([
            'job_id' => $job->id,
            'doc_type' => $type->name(),
            'state' => Document::DRAFT,
            'version' => 1,
            'original_document_id' => $this->original($type, $job->id),
        ]);

        return $document->recorded($context, DocumentDraftCreated::class);
    }

    /**
     * ID opravovaného dokladu, jak ho typ vyžaduje. Doklad jiné firmy je 404 jako neexistující.
     *
     * @throws Rejection
     */
    private function original(DocumentType $type, string $jobId): ?string
    {
        $corrects = $type->corrects();
        if ($corrects === null) {
            return $this->originalDocumentId === null ? null : throw new Rejection('original_not_allowed', 'Tenhle typ dokladu žádný jiný doklad neopravuje.');
        }
        if ($this->originalDocumentId === null) {
            throw new Rejection('original_required', 'Doklad musí odkazovat na doklad, který opravuje.');
        }
        $original = AggregateLookup::find(Document::class, $this->originalDocumentId);
        if ($original->doc_type !== $corrects || $original->state !== Document::ISSUED || $original->job_id !== $jobId) {
            throw new Rejection('invalid_original', 'Opravit jde jen vystavený doklad téže zakázky, který tento typ opravuje.');
        }

        return $original->id;
    }
}
