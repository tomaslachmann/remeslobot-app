<?php

namespace App\Domain\Jobs\InboundRouting\JobContact;

use App\Domain\Jobs\Job;
use App\Domain\Rooms\InboundRouting\InboundRoute;
use Illuminate\Database\Eloquent\Builder;

/**
 * Kontaktní osoba jediné zakázky píše do místnosti jejího zákazníka (#137, CONTEXT: Kontaktní osoba, Místnost).
 * Počítají se všechny zakázky, i uzavřené: zpráva se může týkat i reklamace staré zakázky, a kdyby se počítaly jen
 * otevřené, skončila by u zákazníka té druhé. Nejednoznačné je i to, když je odesílatel sám zákazníkem nějaké zakázky.
 * Zákazníkovi s vymazanými údaji (#296) se do místnosti nic nového nezapisuje. Ve všech těchto případech zpráva zůstane
 * ve vlastní místnosti odesílatele.
 */
final readonly class JobContactRoute implements InboundRoute
{
    public function name(): string
    {
        return 'job_contact';
    }

    public function roomPersonId(string $authorPersonId): ?string
    {
        $jobs = Job::query()
            ->where(fn (Builder $query) => $query
                ->where('customer_person_id', $authorPersonId)
                ->orWhereHas('contacts', fn (Builder $contacts) => $contacts->where('person_id', $authorPersonId)))
            ->with('customer')
            ->limit(2)
            ->get();
        $customer = $jobs->count() === 1 ? $jobs->first()?->customer : null;

        return $customer === null || $customer->id === $authorPersonId || $customer->erased_at !== null ? null : $customer->id;
    }
}
