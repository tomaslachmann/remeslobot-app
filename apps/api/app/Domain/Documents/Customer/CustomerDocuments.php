<?php

namespace App\Domain\Documents\Customer;

use App\Domain\Documents\Document;
use App\Domain\Jobs\Job;
use Illuminate\Database\Eloquent\Builder;

/**
 * Doklady zákazníka (#1879): na kteroukoli jeho zakázku i přímo na něj bez zakázky (`person_id`, ADR 0002). Jediné
 * místo, kde se doklady hledají podle zákazníka; zákazníka jednoho dokladu dává {@see DocumentCustomer}.
 *
 * TODO(#1882): po sloučení lidí zůstává vystavený doklad bez zakázky na sloučeném záznamu (převod `person_id` na
 * výsledného člověka chybí), takže ho čtení přes výsledného člověka nenajde.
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
            ->orWhere(fn (Builder $direct) => self::withoutJob($direct, $customerId)));
    }

    /**
     * Jen doklady přímo na zákazníka bez zakázky (portál odkazu na člověka, #1881). Doklad nese právě jedno z
     * `job_id` a `person_id` (CHECK `documents_customer_check`), takže doklady jeho zakázek sem nepatří.
     *
     * @param  Builder<Document>  $documents
     * @return Builder<Document>
     */
    public static function withoutJob(Builder $documents, string $customerId): Builder
    {
        return $documents->where('person_id', $customerId);
    }
}
