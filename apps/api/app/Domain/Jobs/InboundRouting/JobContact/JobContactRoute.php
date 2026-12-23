<?php

namespace App\Domain\Jobs\InboundRouting\JobContact;

use App\Domain\Jobs\Job;
use App\Domain\People\Roles\PersonRole;
use App\Domain\People\Roles\RoleAssignment;
use App\Domain\Rooms\InboundRouting\InboundRoute;
use Illuminate\Database\Eloquent\Builder;

/**
 * Kontaktní osoba zakázek jediného zákazníka píše do jeho místnosti (#137, CONTEXT: Kontaktní osoba, Místnost; víc zakázek
 * téhož zákazníka: zakladatel 22. 12. 2026, „Do místnosti zákazníka (Doporučeno)“).
 * Počítají se všechny zakázky, i uzavřené: zpráva se může týkat i reklamace staré zakázky, a kdyby se počítaly jen
 * otevřené, skončila by u zákazníka té druhé. Nejednoznačný je i odesílatel, který je sám zákazník (role): může psát o své
 * věci, třeba o faktuře bez zakázky. Pak zpráva zůstane ve vlastní místnosti odesílatele.
 */
final readonly class JobContactRoute implements InboundRoute
{
    public function name(): string
    {
        return 'job_contact';
    }

    public function roomPersonId(string $authorPersonId): ?string
    {
        if (RoleAssignment::query()->where('person_id', $authorPersonId)->where('role', PersonRole::Customer)->exists()) {
            return null;
        }
        $customers = $this->customersOf($authorPersonId);

        return count($customers) === 1 ? $customers[0] : null;
    }

    public function customersOf(string $personId): array
    {
        return Job::query()
            ->whereHas('contacts', fn (Builder $contacts) => $contacts->where('person_id', $personId))
            ->distinct()
            ->get(['customer_person_id'])
            ->map(fn (Job $job): string => $job->customer_person_id)
            ->values()
            ->all();
    }
}
