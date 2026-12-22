<?php

namespace App\Domain\Jobs\InboundRouting\JobContact;

use App\Domain\Jobs\Job;
use App\Domain\People\Roles\PersonRole;
use App\Domain\People\Roles\RoleAssignment;
use App\Domain\Rooms\InboundRouting\InboundRoute;
use Illuminate\Database\Eloquent\Builder;

/**
 * Kontaktní osoba jediné zakázky píše do místnosti jejího zákazníka (#137, CONTEXT: Kontaktní osoba, Místnost).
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
        $customers = Job::query()
            ->whereHas('contacts', fn (Builder $contacts) => $contacts->where('person_id', $authorPersonId))
            ->limit(2)
            ->pluck('customer_person_id');

        return $customers->count() === 1 ? $customers->first() : null;
    }
}
