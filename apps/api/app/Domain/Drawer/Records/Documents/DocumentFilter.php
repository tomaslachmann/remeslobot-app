<?php

namespace App\Domain\Drawer\Records\Documents;

use App\Domain\Documents\Customer\CustomerDocuments;
use App\Domain\Documents\Document;
use App\Domain\Drawer\Records\FilterSchema;
use App\Domain\Drawer\Records\Jobs\JobFilter;
use App\Domain\Drawer\Records\RecordQuery;
use App\Domain\Drawer\Records\TextQuery;
use App\Domain\People\Person;
use App\Domain\People\PersonSearch;
use Illuminate\Database\Eloquent\Builder;

/**
 * Zúžení dokladů (faktury, dobropisy, doklady plateb) podle zákazníka a zakázky z filtrů dotazu a podle jména
 * zákazníka z textu. Zákazník dokladu je zákazník jeho zakázky ({@see JobFilter}), nebo člověk, na kterého doklad
 * zní bez zakázky ({@see CustomerDocuments}, #1879).
 */
final class DocumentFilter
{
    /**
     * @param  Builder<Document>  $documents
     * @return Builder<Document>
     */
    public static function apply(Builder $documents, RecordQuery $query): Builder
    {
        $person = $query->personId();
        if ($person !== null) {
            CustomerDocuments::of($documents, $person);
        }
        $job = $query->filter(FilterSchema::JOB);
        if (is_string($job)) {
            $documents->where('job_id', $job);
        }

        return $documents;
    }

    /**
     * Doklady, jejichž zákazník vyhovuje textu (jméno nebo krátké jméno).
     *
     * @param  Builder<Document>  $documents
     * @return Builder<Document>
     */
    public static function ofCustomerMatching(Builder $documents, TextQuery $text): Builder
    {
        return $documents->where(fn (Builder $owned) => JobFilter::ofCustomerMatching($owned, $text)
            ->orWhereIn('person_id', $text->apply(Person::query(), PersonSearch::COLUMNS)->select('id')));
    }
}
