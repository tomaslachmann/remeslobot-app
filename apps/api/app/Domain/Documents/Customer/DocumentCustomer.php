<?php

namespace App\Domain\Documents\Customer;

use App\Domain\Actions\AggregateLookup;
use App\Domain\Documents\Document;
use App\Domain\Jobs\JobCustomer;
use App\Domain\People\Person;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Zákazník dokladu (CONTEXT: Doklad, Odběratel): jediné místo, které ho z dokladu odvozuje (#1878). Načítá se ve firmě
 * z `CompanyContext::run()` volajícího.
 */
final class DocumentCustomer
{
    /**
     * ID člověka, který je zákazníkem dokladu `$document`: zákazník zakázky dokladu, a doklad bez zakázky přímo svůj
     * člověk (ADR 0002, #1884). Vyplněné je právě jedno z obou, hlídá to CHECK `documents_customer_check`.
     *
     * @throws ModelNotFoundException zakázka nebo člověk ve firmě není
     */
    public static function of(Document $document): string
    {
        return $document->job_id === null
            ? AggregateLookup::find(Person::class, (string) $document->person_id)->id
            : JobCustomer::of($document->job_id);
    }
}
