<?php

namespace App\Domain\Assistant\Context\Dossier\OpenItems\Documents;

use App\Domain\Assistant\Context\Dossier\Subjects\DossierSubject;
use App\Domain\Documents\Customer\CustomerDocuments;
use App\Domain\Documents\Customer\ErasedCustomerDocuments;
use App\Domain\Documents\Document;
use Illuminate\Database\Eloquent\Builder;

/**
 * Které doklady patří ohnisku složky: u zakázky její doklady, u člověka doklady jeho zakázek i doklady na něj bez
 * zakázky ({@see CustomerDocuments}, #1879), u firmy (porada) doklady celé firmy. Jediné místo té hranice pro
 * otevřené doklady ({@see DocumentItems}) i postřehy z dokladů.
 *
 * @phpstan-import-type Focus from DossierSubject
 */
final class FocusDocuments
{
    /**
     * `$documents` zúžené na ohnisko, bez dokladů vymazaných zákazníků ({@see ErasedCustomerDocuments}, #297: Bára je
     * sama nepřipomíná ani z nich nic nenavrhuje); `null`, když se doklady ohniska netýkají (místnost bez člověka).
     *
     * @param  Focus  $focus
     * @param  Builder<Document>  $documents
     * @return Builder<Document>|null
     */
    public static function of(array $focus, Builder $documents): ?Builder
    {
        $documents = ErasedCustomerDocuments::without($documents);
        if ($focus['job_id'] !== null) {
            return $documents->where('job_id', $focus['job_id']);
        }
        if ($focus['person_id'] !== null) {
            return CustomerDocuments::of($documents, $focus['person_id']);
        }

        return isset($focus['company_wide']) ? $documents : null;
    }
}
