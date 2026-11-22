<?php

namespace App\Domain\Documents\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\ExpectsVersion;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\FreeForUser\FreeForUser;
use App\Domain\Documents\Document;
use App\Domain\Documents\Events\DocumentDraftDeleted;
use Illuminate\Support\Facades\DB;

/**
 * Smaže koncept dokladu i s položkami (ADR 0038: skutečně se maže jen koncept). Koncept číslo z řady
 * nemá, takže smazání v řadě díru nenechá. Vystavený doklad smazat nejde, opravuje se dobropisem
 * (ADR 0003); smazání vystaveného dokladu odmítne i databáze (trigger `protect_document`).
 */
final readonly class DeleteDocumentDraft implements CustomerNever, ExpectsVersion, FreeForUser
{
    public function __construct(public string $documentId, public int $expectedVersion) {}

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        $document = LockedAggregate::find(Document::class, $this->documentId);
        AggregateVersion::expect($document, $this->expectedVersion);
        if ($document->state !== Document::DRAFT) {
            throw new Rejection('document_issued', 'Vystavený doklad nejde smazat. Opravit ho jde jen dobropisem.');
        }
        $result = $document->recorded($context, DocumentDraftDeleted::class);
        DB::table('document_lines')->where('document_id', $document->id)->delete();
        $document->delete();

        return $result;
    }
}
