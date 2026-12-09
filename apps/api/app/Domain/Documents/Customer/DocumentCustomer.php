<?php

namespace App\Domain\Documents\Customer;

use App\Domain\Documents\Document;
use App\Domain\Documents\Snapshot\Parties;
use App\Domain\Jobs\JobCustomer;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Zákazník dokladu (CONTEXT: Doklad, Odběratel): jediné místo, které ho z dokladu odvozuje. Sdílí ho strop dohod
 * akcí dokladu a plateb, soubory dokladu, odběratel ve snapshotu ({@see Parties::buyer()})
 * i karty vystavení, dobropisu a platby (#1878). Načítá se ve firmě z `CompanyContext::run()` volajícího.
 */
final class DocumentCustomer
{
    /**
     * ID člověka, který je zákazníkem dokladu `$document`. Dnes je to zákazník zakázky dokladu.
     * TODO(#1884): doklad na člověka bez zakázky vrátí přímo svého člověka.
     *
     * @throws ModelNotFoundException zakázka ve firmě není
     */
    public static function of(Document $document): string
    {
        return JobCustomer::of($document->job_id);
    }
}
