<?php

namespace App\Domain\Documents\Customer;

use App\Domain\Documents\Document;
use App\Domain\Jobs\Job;
use App\Domain\People\Person;
use Illuminate\Database\Eloquent\Builder;

/**
 * Doklady zákazníka (#1879): na kteroukoli jeho zakázku i přímo na něj bez zakázky (`person_id`, ADR 0002). Jediné
 * místo, kde se doklady hledají podle zákazníka; zákazníka jednoho dokladu dává {@see DocumentCustomer}.
 */
final class CustomerDocuments
{
    /**
     * @param  Builder<Document>  $documents
     * @return Builder<Document>
     */
    public static function of(Builder $documents, string $customerId): Builder
    {
        return self::ofAny($documents, Person::query()->whereKey($customerId));
    }

    /**
     * Doklady kteréhokoli z vybraných lidí.
     *
     * @param  Builder<Document>  $documents
     * @param  Builder<Person>  $customers
     * @return Builder<Document>
     */
    public static function ofAny(Builder $documents, Builder $customers): Builder
    {
        $ids = fn () => (clone $customers)->select('id');

        return $documents->where(fn (Builder $owned) => $owned
            ->whereIn('job_id', Job::query()->whereIn('customer_person_id', $ids())->select('id'))
            ->orWhereIn('person_id', $ids()));
    }
}
