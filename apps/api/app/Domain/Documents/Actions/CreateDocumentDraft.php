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
use App\Domain\Jobs\JobCustomer;
use App\Domain\People\Merge\UnmergedPerson;

/**
 * Založí koncept dokladu u zakázky, nebo bez ní přímo na člověka (ADR 0002, #1885). Koncept nic neposílá a nebere
 * číslo z řady, proto je za uživatele volný jako koncept nabídky; zákazník doklady nezakládá. Obsah konceptu (položky,
 * den plnění) zapíše až další akce s vystavením (#48 část B).
 *
 * Doklad patří právě jednomu: zakázce `$jobId`, nebo člověku `$personId` (`owner_required`). Na člověka smí jen typ,
 * který to dovolí ({@see DocumentType::allowsWithoutJob()}, jinak `job_required`); sloučený člověk se odmítne kódem
 * `person_merged` jako u jiných zápisů přes člověka. Typ, který opravuje jiný doklad (dobropis), musí odkazovat na
 * vystavený doklad opravovaného typu se stejným zařazením (táž zakázka, nebo týž člověk); ostatní typy na nic
 * neodkazují. K vymazanému člověku ani k jeho zakázce (`person_erased`) nejde založit nic než koncept, který opravuje jeho
 * vystavený doklad (#297): nevystavené koncepty mu výmaz smazal (#1570).
 */
final readonly class CreateDocumentDraft implements Action, CustomerNever, FreeForUser
{
    public function __construct(public ?string $jobId, public string $docType, public ?string $originalDocumentId = null, public ?string $personId = null) {}

    /** Koncept na člověka `$personId` bez zakázky. */
    public static function forPerson(string $personId, string $docType, ?string $originalDocumentId = null): self
    {
        return new self(null, $docType, $originalDocumentId, $personId);
    }

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        $type = app(DocumentTypes::class)->find($this->docType) ?? throw new Rejection('unknown_document_type', 'Neznámý typ dokladu.');
        $owner = $this->owner($type);
        $document = Document::query()->create([
            ...$owner,
            'doc_type' => $type->name(),
            'state' => Document::DRAFT,
            'version' => 1,
            'original_document_id' => $this->original($type, $owner),
        ]);

        return $document->recorded($context, DocumentDraftCreated::class);
    }

    /**
     * Komu koncept patří: zakázka, nebo člověk. Cizí zakázka nebo člověk je 404 jako neexistující.
     *
     * @return array{job_id: string|null, person_id: string|null}
     *
     * @throws Rejection
     */
    private function owner(DocumentType $type): array
    {
        if (($this->jobId === null) === ($this->personId === null)) {
            throw new Rejection('owner_required', 'Doklad musí patřit buď zakázce, nebo člověku, ne oběma a ne nikomu.');
        }
        // Opravit vystavený doklad jde i po výmazu zákazníka (#297): odběratele dá snímek opravovaného dokladu, ne člověk.
        if ($this->jobId !== null) {
            $job = $type->corrects() === null ? JobCustomer::shareForText($this->jobId) : AggregateLookup::find(Job::class, $this->jobId);

            return ['job_id' => $job->id, 'person_id' => null];
        }
        $person = $type->corrects() === null ? UnmergedPerson::share((string) $this->personId) : UnmergedPerson::shareEvenErased((string) $this->personId);
        if (! $type->allowsWithoutJob()) {
            throw new Rejection('job_required', 'Tenhle typ dokladu patří vždy k zakázce.');
        }

        return ['job_id' => null, 'person_id' => $person->id];
    }

    /**
     * ID opravovaného dokladu, jak ho typ vyžaduje. Doklad jiné firmy je 404 jako neexistující.
     *
     * @param  array{job_id: string|null, person_id: string|null}  $owner
     *
     * @throws Rejection
     */
    private function original(DocumentType $type, array $owner): ?string
    {
        $corrects = $type->corrects();
        if ($corrects === null) {
            return $this->originalDocumentId === null ? null : throw new Rejection('original_not_allowed', 'Tenhle typ dokladu žádný jiný doklad neopravuje.');
        }
        if ($this->originalDocumentId === null) {
            throw new Rejection('original_required', 'Doklad musí odkazovat na doklad, který opravuje.');
        }
        $original = AggregateLookup::find(Document::class, $this->originalDocumentId);
        // Sloučení lidí i přiřazení k zakázce převádí fakturu a její dobropisy spolu (#1882), takže zařazení zůstane stejné.
        $sameOwner = $original->job_id === $owner['job_id'] && $original->person_id === $owner['person_id'];
        if ($original->doc_type !== $corrects || $original->state !== Document::ISSUED || ! $sameOwner) {
            throw new Rejection('invalid_original', 'Opravit jde jen vystavený doklad, který tento typ opravuje, u téže zakázky nebo téhož člověka.');
        }

        return $original->id;
    }
}
