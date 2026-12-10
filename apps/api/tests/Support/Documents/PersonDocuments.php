<?php

namespace Tests\Support\Documents;

use App\Domain\Company\Company;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;

/**
 * Doklad na člověka bez zakázky pro testy: žádná cesta aplikace ho zatím nezaloží (#1885), proto se vystavený
 * doklad přesune pod člověka příkazem vlastníka databáze s vypnutým triggerem neměnnosti, jako zásah mimo aplikaci.
 * Změnu vidí jen testy bez obalující transakce (Integration).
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
