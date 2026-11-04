<?php

namespace App\Domain\Jobs;

use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Zákazník zakázky pro akci, která ho deklaruje ({@see ConcernsCustomer}): načtený ve firmě akce
 * z `CompanyContext::run()` volajícího. Zakázku jiné firmy nenajde (404, jako akce sama).
 */
final class JobCustomer
{
    /** @throws ModelNotFoundException */
    public static function of(string $jobId): string
    {
        return AggregateLookup::find(Job::class, $jobId)->customer_person_id;
    }
}
