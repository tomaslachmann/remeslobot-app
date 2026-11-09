<?php

namespace App\Domain\Jobs;

use App\Domain\Rooms\RoomCustomer;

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

        return is_string($customer) ? (self::ofCustomers([$customer])[0] ?? null) : null;
    }

    /**
     * Místnosti zákazníků hromadně jedním dotazem; zákazník, který ještě nepsal, ji nemá a ve výsledku chybí.
     *
     * @template TKey of array-key
     *
     * @param  array<TKey, string>  $customers  ID člověka pod libovolným klíčem
     * @return array<TKey, string> ID místnosti pod stejným klíčem
     */
    public static function ofCustomers(array $customers): array
    {
        $rooms = RoomCustomer::roomIdsOfPeople(array_values(array_unique($customers)));

        return array_filter(array_map(fn (string $customer) => $rooms[$customer] ?? null, $customers), is_string(...));
    }
}
