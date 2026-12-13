<?php

namespace App\Domain\People\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\People\Events\PersonIdentifierComplained;
use App\Domain\People\Identifiers\PersonIdentifier;
use App\Domain\People\PersonCustomer;

/**
 * Stížnost příjemce u poskytovatele (#1594): zprávu od nás označil jako spam. Identifikátor dostane okamžik
 * stížnosti (`complained_at`) a na tu adresu už nic neodejde, ani od řemeslníka: stížnosti ohrožují odesílání
 * celé služby. Jiná adresa téhož člověka a zákaz kontaktu na jeho slovo (#1038) se nemění.
 * TODO(#244): odeslání e-mailu vybírá adresu bez `complained_at` a bez ní kanál nenabídne (`Transport::reaches`).
 *
 * Zapisuje ji adaptér poskytovatele z ověřeného webhooku, ne model ani uživatel. Třída rizika je volná jako
 * u zákazu kontaktu: je to vůle příjemce o něm samém, nic ven nepošle. Opakovaná stížnost nic nezapíše
 * (`changed` je `false`).
 */
final readonly class RecordIdentifierComplaint implements Action, ConcernsCustomer, Free
{
    public function __construct(public string $identifierId) {}

    public function customerId(): string
    {
        return PersonCustomer::of(AggregateLookup::find(PersonIdentifier::class, $this->identifierId)->person_id);
    }

    public function handle(ActionContext $context): array
    {
        $identifier = LockedAggregate::find(PersonIdentifier::class, $this->identifierId);
        $changed = $identifier->getAttribute('complained_at') === null;

        if ($changed) {
            $identifier->forceFill(['complained_at' => now()])->save();
            $context->record(PersonIdentifierComplained::class, $identifier->person_id, [
                'identifier_id' => $identifier->id,
                'type' => $identifier->type,
            ]);
        }

        return ['identifier_id' => $identifier->id, 'person_id' => $identifier->person_id, 'changed' => $changed];
    }
}
