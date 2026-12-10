<?php

namespace App\Domain\Documents\Customer;

use App\Domain\Documents\Document;
use App\Domain\Jobs\Job;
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
        return $documents->where(fn (Builder $owned) => $owned
            ->whereIn('job_id', Job::query()->where('customer_person_id', $customerId)->select('id'))
            ->orWhere('person_id', $customerId));
    }
}
