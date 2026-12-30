<?php

namespace App\Domain\Jobs\InboundRouting\JobContact;

use App\Domain\Jobs\CloseReason;
use App\Domain\Jobs\Job;
use App\Domain\People\Roles\PersonRole;
use App\Domain\People\Roles\RoleAssignment;
use App\Domain\Rooms\InboundRouting\InboundRoute;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Kontaktní osoba zakázek jediného zákazníka píše do jeho místnosti (#137, CONTEXT: Kontaktní osoba, Místnost; víc zakázek
 * téhož zákazníka: zakladatel 22. 12. 2026, „Do místnosti zákazníka (Doporučeno)“), i když jsou všechny uzavřené.
 *
 * Při zakázkách víc zákazníků rozhodnou ty, které se právě řeší ({@see JobsAtHand}): patří-li jedinému zákazníkovi, zpráva je
 * jeho; jinak zůstane v její místnosti a zakázku vybere řemeslník ({@see self::jobsToAsk()}, zakladatel 30. 12. 2026).
 * Zakázky zákazníka s vymazanými údaji se nepočítají: k němu se nic nového nezapisuje.
 *
 * Odesílatel, který je sám zákazník (role), může psát o své věci, třeba o faktuře bez zakázky: zpráva zůstane v jeho vlastní
 * místnosti a nikdo se na ni neptá.
 */
final readonly class JobContactRoute implements InboundRoute
{
    public function __construct(private JobsAtHand $atHand) {}

    public function name(): string
    {
        return 'job_contact';
    }

    public function roomPersonId(string $authorPersonId): ?string
    {
        $customers = self::customers($this->candidates($authorPersonId));

        return count($customers) === 1 ? $customers[0] : null;
    }

    public function jobsToAsk(string $authorPersonId): array
    {
        $jobs = $this->candidates($authorPersonId);

        return count(self::customers($jobs)) > 1 ? array_values($jobs->map(fn (Job $job): string => $job->id)->all()) : [];
    }

    public function customersOf(string $personId): array
    {
        return self::customers(self::jobsOf($personId)->get());
    }

    /**
     * Zakázky, kterých se zpráva odesílatele může týkat. Když se právě neřeší žádná, není podle čeho vybrat a jsou to všechny
     * (kromě založených omylem).
     *
     * @return Collection<int, Job>
     */
    private function candidates(string $authorPersonId): Collection
    {
        if (RoleAssignment::query()->where('person_id', $authorPersonId)->where('role', PersonRole::Customer)->exists()) {
            return new Collection;
        }
        $jobs = self::jobsOf($authorPersonId)->whereHas('customer', fn (Builder $customer) => $customer->whereNull('erased_at'))
            ->orderBy('created_at')->orderBy('id')->get();
        if (count(self::customers($jobs)) < 2) {
            return $jobs;
        }
        $atHand = $this->atHand->among($jobs);

        return $atHand->isNotEmpty() ? $atHand : $jobs->filter(fn (Job $job): bool => $job->close_reason !== CloseReason::CreatedByMistake)->values();
    }

    /** @return Builder<Job> */
    private static function jobsOf(string $personId): Builder
    {
        return Job::query()->whereHas('contacts', fn (Builder $contacts) => $contacts->where('person_id', $personId));
    }

    /**
     * @param  Collection<int, Job>  $jobs
     * @return list<string>
     */
    private static function customers(Collection $jobs): array
    {
        return array_values($jobs->map(fn (Job $job): string => $job->customer_person_id)->unique()->all());
    }
}
