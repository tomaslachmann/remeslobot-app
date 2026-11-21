<?php

namespace App\Domain\People\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\People\Events\PersonContactRefusalChanged;
use App\Domain\People\Person;

/**
 * Zákaz kontaktu (#1038, zakladatel 12. 11. 2026: „Už v pilotu“): zákazník řekl „nepište mi“ (`refused = true`),
 * nebo výslovně „zase pište“ (`false`). Žádost pozná model, kód text nečte (ADR 0041). Zákaz platí jen pro Báru:
 * sama zákazníkovi nepíše žádným kanálem, odpoví mu, když napíše nebo zavolá sám, a řemeslník mu psát smí
 * (hranici hlídají odchozí zprávy). Třída rizika je volná: je to přání zákazníka o něm samém, nic ven nepošle
 * a řemeslníkovi nic nebere. Člověka dává tah, nikdy argument modelu. Stejný stav znovu nic nezapíše (`changed` je `false`).
 */
final readonly class SetContactRefusal implements Action, ConcernsCustomer, Free
{
    public function __construct(public string $personId, public bool $refused) {}

    public function customerId(): string
    {
        return Person::query()->findOrFail($this->personId)->id;
    }

    public function handle(ActionContext $context): array
    {
        $person = LockedAggregate::find(Person::class, $this->personId);
        $changed = $person->contact_refused !== $this->refused;

        if ($changed) {
            $person->contact_refused = $this->refused;
            AggregateVersion::advance($person, $person->version);
            $person->save();
            $context->record(PersonContactRefusalChanged::class, $person->id, ['refused' => $this->refused]);
        }

        return ['person_id' => $person->id, 'contact_refused' => $person->contact_refused, 'changed' => $changed, 'version' => $person->version];
    }
}
