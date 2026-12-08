<?php

namespace App\Domain\Jobs\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\LinksAggregates;
use App\Domain\Events\Schema\Field;

/**
 * Zakázka přešla na jiného zákazníka. V logu jsou jen ID předchozího a nového člověka (ADR 0040).
 */
final class JobCustomerChanged implements EventType, LinksAggregates
{
    use BelongsToJob;

    public function name(): string
    {
        return 'job.customer_changed';
    }

    public function version(): int
    {
        return 1;
    }

    public function payload(): array
    {
        return [
            'previous_customer_person_id' => Field::id(),
            'customer_person_id' => Field::id(),
        ];
    }
}
