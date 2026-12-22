<?php

namespace App\Domain\Jobs;

use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Rejection;
use App\Domain\People\Merge\UnmergedPerson;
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

    /**
     * Zakázka pro úpravu ({@see LockedAggregate}), do které se zapisuje volný text nebo adresa `$text`. Když je její zákazník
     * vymazaný, zápis odmítne `person_erased` (#296): zakázku jde dál vést, osobní údaj se do ní nevrátí. Bez textu
     * (jen změna stavu) se zákazník nečte ani nezamyká.
     *
     * @throws ModelNotFoundException
     * @throws Rejection
     */
    public static function lockForText(string $jobId, ?string $text): Job
    {
        if (trim((string) $text) !== '') {
            self::refuseErased($jobId);
        }

        return LockedAggregate::find(Job::class, $jobId);
    }

    /**
     * Odmítne zápis k zakázce vymazaného zákazníka. Zákazníka zamkne `FOR SHARE` do konce transakce, takže souběžný výmaz
     * počká; volá se před zámkem zakázky (člověk před zakázkou, jako u výmazu a sloučení lidí).
     *
     * @throws ModelNotFoundException
     * @throws Rejection
     */
    public static function refuseErased(string $jobId): void
    {
        UnmergedPerson::refuseErased(UnmergedPerson::shareCurrent(self::of($jobId)));
    }
}
