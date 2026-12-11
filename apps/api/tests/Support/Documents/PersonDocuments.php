<?php

namespace Tests\Support\Documents;

use App\Domain\Company\Company;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;

/**
 * Vystavený doklad přesunutý pod člověka bez zakázky, zkratka pro testy, kterým stačí hotový doklad u zakázky:
 * příkazem vlastníka databáze s vypnutým triggerem neměnnosti, jako zásah mimo aplikaci. Cestu aplikace (koncept na
 * člověka `CreateDocumentDraft::forPerson`, #1885) zkouší `PersonDocumentDraftsTest`. Změnu vidí jen testy bez
 * obalující transakce (Integration).
 */
final class PersonDocuments
{
    public static function move(Company $company, string $documentId, string $personId): void
    {
        $owner = DB::connection(Connections::OWNER);
        $owner->statement('alter table documents disable trigger document_immutable');
        try {
            expect($owner->affectingStatement('update documents set job_id = null, person_id = ? where company_id = ? and id = ?', [$personId, $company->id, $documentId]))->toBe(1);
        } finally {
            $owner->statement('alter table documents enable trigger document_immutable');
        }
    }
}
