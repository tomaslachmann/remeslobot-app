<?php

namespace App\Domain\Jobs;

use App\Domain\Rooms\Room;

/**
 * Místnost zákazníka zakázky: tam se s ním mluví o všem, co se k zakázce váže. Čte ve firmě
 * z `CompanyContext::run()` volajícího.
 */
final class JobCustomerRoom
{
    /** ID místnosti; `null`, když zakázka ve firmě není, nebo zákazník místnost nemá. */
    public static function of(string $jobId): ?string
    {
        $customer = Job::query()->whereKey($jobId)->value('customer_person_id');
        $room = is_string($customer) ? Room::query()->where('person_id', $customer)->value('id') : null;

        return is_string($room) ? $room : null;
    }
}
