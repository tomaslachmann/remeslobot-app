<?php

namespace App\Domain\Proposals\Subjects\Job;

use App\Domain\Actions\AggregateLookup;
use App\Domain\Events\CueSubject;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobCustomer;
use App\Domain\Jobs\JobCustomerRoom;
use App\Domain\Proposals\Subjects\SubjectsOfPersons;
use Illuminate\Support\Str;

/**
 * Návrh nad zakázkou (#1158): otázka nebo oznámení řemeslníkovi z myšlení nad zakázkou (ADR 0044), která
 * nemusí mít vlastní místnost. Zákazník je zákazník zakázky, z karty se přejde do jeho místnosti.
 */
final readonly class JobSubject implements SubjectsOfPersons
{
    public const string NAME = 'job';

    public function name(): string
    {
        return self::NAME;
    }

    public function assertExists(string $id): void
    {
        AggregateLookup::find(Job::class, $id);
    }

    public function customerId(string $id): string
    {
        return JobCustomer::of($id);
    }

    /** Místnost zákazníka zakázky; zákazník, který ještě nepsal, ji nemá (jako u termínu, #547). */
    public function roomIds(array $ids): array
    {
        /** @var array<string, string> $customers */
        $customers = Job::query()->whereIn('id', $ids)->pluck('customer_person_id', 'id')->all();

        return JobCustomerRoom::ofCustomers($customers);
    }

    public function ownedBySubjectUser(): bool
    {
        return false;
    }

    /** Návrh nad zakázkou, který nevyšel, budí myšlení nad toutéž zakázkou, dokud ve firmě je. */
    public function cueSubject(string $id): ?CueSubject
    {
        return Str::isUuid($id) && Job::query()->whereKey($id)->exists() ? CueSubject::job($id) : null;
    }

    public function mergedIds(string $id): array
    {
        return [$id];
    }

    public function idsOfPersons(array $personIds): array
    {
        return array_values(Job::query()->whereIn('customer_person_id', $personIds)->orderBy('id')->get(['id'])->map(fn (Job $job): string => $job->id)->all());
    }
}
