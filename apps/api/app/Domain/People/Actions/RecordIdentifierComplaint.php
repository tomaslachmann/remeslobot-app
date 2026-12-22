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
use App\Domain\People\Identifiers\IdentifierComplaint;
use App\Domain\People\Identifiers\PersonIdentifier;
use App\Domain\People\Person;
use App\Domain\People\PersonCustomer;
use App\Domain\Rooms\Outbound\Actions\RecordDispatch;

/**
 * Stížnost příjemce u poskytovatele (#1594): zprávu od nás označil jako spam. Stížnost patří adrese ve firmě
 * ({@see IdentifierComplaint}): na tu adresu se už nedá psát ({@see Person::reachableIdentifiers()}), ani za
 * řemeslníka a ani když se odebere a přidá znovu, témuž nebo jinému člověku (#244): stížnosti ohrožují odesílání
 * celé služby. Jiná adresa téhož člověka, táž adresa v jiné firmě a zákaz kontaktu na jeho slovo (#1038) se nemění.
 *
 * Je to signál poskytovatele, ne vůle vyslovená v rozhovoru: zapisuje ho jen systém z ověřeného webhooku jako
 * {@see RecordDispatch}, jiného aktéra akce odmítne (`system_required`).
 * Opakovaná stížnost na tutéž adresu nic nezapíše, ani pod novým identifikátorem (`changed` je `false`).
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
        $changed = IdentifierComplaint::query()->firstOrCreate(
            ['type' => $identifier->type, 'value_normalized' => $identifier->value_normalized],
            ['complained_at' => now()],
        )->wasRecentlyCreated;

        if ($changed) {
            $context->record(PersonIdentifierComplained::class, $identifier->person_id, [
                'identifier_id' => $identifier->id,
                'type' => $identifier->type,
            ]);
        }

        return ['identifier_id' => $identifier->id, 'person_id' => $identifier->person_id, 'changed' => $changed];
    }
}
