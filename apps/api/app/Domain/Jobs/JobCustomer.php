<?php

namespace App\Domain\Jobs;

use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\ConflictException;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Rejection;
use App\Domain\People\Merge\UnmergedPerson;
use Illuminate\Database\Eloquent\Builder;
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

    /** Je zákazníkem zakázky `$jobId` teď člověk `$personId`? Jen pro čtení, bez zámku; zakázka, která ve firmě není, ne. */
    public static function is(string $jobId, ?string $personId): bool
    {
        return $personId !== null && Job::query()->whereKey($jobId)->where('customer_person_id', $personId)->exists();
    }

    /**
     * Je zákazníkem zakázky `$jobId` teď někdo z lidí `$personIds`? Jen pro čtení, bez zámku.
     *
     * @param  list<string>  $personIds
     */
    public static function isAnyOf(string $jobId, array $personIds): bool
    {
        return $personIds !== [] && Job::query()->whereKey($jobId)->whereIn('customer_person_id', $personIds)->exists();
    }

    /**
     * Které ze zakázek `$jobIds` jsou otevřené zakázky člověka `$personId` ({@see JobStatusPolicy::openStatuses()}), podle
     * ID. Jen pro čtení, bez zámku.
     *
     * @param  list<string>  $jobIds
     * @return list<string>
     */
    public static function openAmong(array $jobIds, string $personId): array
    {
        /** @var list<string> $ids */
        $ids = Job::query()->whereKey($jobIds)->where('customer_person_id', $personId)->whereIn('status', app(JobStatusPolicy::class)->openStatuses())->orderBy('id')->pluck('id')->all();

        return $ids;
    }

    /** Je zákazník zakázky vymazaný (#296)? Jen pro čtení, bez zámku; zakázka, která ve firmě není, ne. */
    public static function erased(string $jobId): bool
    {
        return self::jobsOfErased()->whereKey($jobId)->exists();
    }

    /**
     * Zakázky vymazaných zákazníků (#296, #297), jen pro čtení ve firmě z kontextu volajícího.
     *
     * @return Builder<Job>
     */
    public static function jobsOfErased(): Builder
    {
        return Job::query()->whereHas('customer', fn (Builder $customer) => $customer->whereNotNull('erased_at'));
    }

    /**
     * Odmítne krok, který by u zamčené zakázky `$job` vymazaného zákazníka znovu něco otevřel (`person_erased`, #296):
     * znovuotevření zakázky a odeslání nabídky. Zákazníka nezamyká: souběžný výmaz čeká na zámek zakázky a co krok
     * otevřel, pak uzavře.
     *
     * @throws Rejection
     */
    public static function refuseReopening(Job $job): void
    {
        UnmergedPerson::refuseErased($job->customer()->firstOrFail());
    }

    /**
     * Zakázka pro úpravu ({@see LockedAggregate}), do které se zapisuje volný text nebo adresa `$text`. Když je její zákazník
     * vymazaný, zápis odmítne `person_erased` (#296): zakázku jde dál vést, osobní údaj se do ní nevrátí. Bez textu
     * (jen změna stavu) se zákazník nečte ani nezamyká. Když zakázka mezitím přešla na jiného zákazníka
     * (`ChangeJobCustomer`), skončí zápis konfliktem: zamčený je ten původní a nový mohl být vymazaný.
     *
     * @throws ConflictException
     * @throws ModelNotFoundException
     * @throws Rejection
     */
    public static function lockForText(string $jobId, ?string $text): Job
    {
        $customerId = trim((string) $text) === '' ? null : self::refuseErased($jobId);
        $job = LockedAggregate::find(Job::class, $jobId);

        return $customerId === null ? $job : self::stillOf($job, $customerId);
    }

    /**
     * Zakázka, na kterou zápis jen odkáže (nový termín), zamčená `FOR SHARE` i se svým zákazníkem do konce transakce:
     * souběžný výmaz zákazníka i změna zakázky počkají a zápis čte stav, který po nich platí. Zápisy k téže zakázce
     * na sebe nečekají.
     *
     * @throws ConflictException
     * @throws ModelNotFoundException
     */
    public static function share(string $jobId): Job
    {
        $customerId = UnmergedPerson::shareCurrent(self::of($jobId))->id;

        return self::stillOf(AggregateLookup::shared(Job::class, $jobId), $customerId);
    }

    /**
     * {@see self::share()} pro zápis textu, který by vymazaného zákazníka mohl jmenovat (dohoda, paměť): odmítne ho
     * `person_erased` (#296).
     *
     * @throws ConflictException
     * @throws ModelNotFoundException
     * @throws Rejection
     */
    public static function shareForText(string $jobId): Job
    {
        $customerId = self::refuseErased($jobId);

        return self::stillOf(AggregateLookup::shared(Job::class, $jobId), $customerId);
    }

    /**
     * ID zakázek, jejichž zákazníkem je někdo z `$personIds`, zamčených pro krok výmazu člověka: v pořadí podle ID a
     * `FOR NO KEY UPDATE`, takže kroky na sebe nečekají křížem a zápis, který zakázku drží sdíleně, počká. Krok
     * je bere až po zámku člověka a před svými řádky (člověk → zakázka → řádek).
     *
     * @param  list<string>  $personIds
     * @return list<string>
     */
    public static function lockJobsOf(array $personIds): array
    {
        return array_values(Job::query()->whereIn('customer_person_id', $personIds)->orderBy('id')->lock('for no key update')->get(['id'])->map(fn (Job $job): string => $job->id)->all());
    }

    /**
     * Zamčená zakázka má pořád zákazníka, kterého zápis zamkl před ní; jinak konflikt.
     *
     * @throws ConflictException
     */
    private static function stillOf(Job $job, string $customerId): Job
    {
        if ($job->customer_person_id !== $customerId) {
            throw new ConflictException("Zakázka {$job->id} mezitím přešla na jiného zákazníka.");
        }

        return $job;
    }

    /**
     * Odmítne zápis k zakázce vymazaného zákazníka. Zákazníka zamkne `FOR SHARE` do konce transakce, takže souběžný výmaz
     * počká; volá se před zámkem zakázky (člověk před zakázkou, jako u výmazu a sloučení lidí).
     *
     * @return string ID zamčeného zákazníka
     *
     * @throws ModelNotFoundException
     * @throws Rejection
     */
    private static function refuseErased(string $jobId): string
    {
        $customer = UnmergedPerson::shareCurrent(self::of($jobId));
        UnmergedPerson::refuseErased($customer);

        return $customer->id;
    }
}
