<?php

namespace App\Domain\People\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Actions\Risk\WithoutArea;
use App\Domain\People\Events\PersonIdentifierComplained;
use App\Domain\People\Identifiers\PersonIdentifier;
use App\Domain\People\Person;
use App\Domain\People\PersonCustomer;
use App\Domain\Rooms\Outbound\Actions\RecordDispatch;

/**
 * Stížnost příjemce u poskytovatele (#1594): zprávu od nás označil jako spam. Identifikátor dostane okamžik
 * stížnosti (`complained_at`), člověku se na něj už nedá ozvat ({@see Person::reachableIdentifiers()}), ani za
 * řemeslníka: stížnosti ohrožují odesílání celé služby. Jiná adresa téhož člověka a zákaz kontaktu na jeho slovo
 * (#1038) se nemění.
 * TODO(#244): odeslání e-mailu vybírá adresu z {@see Person::reachableIdentifiers()} a bez ní kanál nenabídne
 * (`Transport::reaches`).
 *
 * Je to signál poskytovatele, ne vůle vyslovená v rozhovoru: zapisuje ho jen systém z ověřeného webhooku jako
 * {@see RecordDispatch}, jiného aktéra akce odmítne (`system_required`).
 * Opakovaná stížnost nic nezapíše (`changed` je `false`).
 */
final readonly class RecordIdentifierComplaint implements Action, ConcernsCustomer, ConfirmUntilGranted, WithoutArea
{
    public function __construct(public string $identifierId) {}

    public function customerId(): string
    {
        return PersonCustomer::of(AggregateLookup::find(PersonIdentifier::class, $this->identifierId)->person_id);
    }

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        if ($context->actor->kind !== ActorKind::System) {
            throw new Rejection('system_required', 'Stížnost příjemce zapisuje jen systém z ověřeného webhooku poskytovatele.');
        }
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
