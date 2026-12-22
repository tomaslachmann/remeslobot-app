<?php

namespace App\Domain\People\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Actions\Risk\WithoutArea;
use App\Domain\People\Events\PersonIdentifierComplained;
use App\Domain\People\Identifiers\IdentifierComplaint;
use App\Domain\People\Identifiers\IdentifierFingerprint;
use App\Domain\People\Identifiers\IdentifierTypes;
use App\Domain\People\Identifiers\InvalidIdentifier;
use App\Domain\People\Identifiers\PersonIdentifier;
use App\Domain\People\Internal\PersonRecords;
use App\Domain\People\Person;
use App\Domain\People\PersonLookup;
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
 * Stížnosti chodí se zpožděním, proto platí i pro adresu, kterou mezitím někdo odebral: zapíše se, jen bez události,
 * protože ji nemá kdo dostat.
 *
 * Adresa je soukromá vlastnost, takže se nezapíše do vstupu příkazu (`action_invocations.input`) a ve výsledku není ani
 * člověk: po výmazu nesmí po stížnosti zbýt čitelná adresa ani odkaz na člověka (ADR 0040). Adresu pozná klíč
 * opakování, který z jejího otisku ({@see IdentifierFingerprint}) skládá volající.
 */
final readonly class RecordIdentifierComplaint implements Action, ConcernsCustomer, ConfirmUntilGranted, WithoutArea
{
    public function __construct(public string $type, private string $value) {}

    /** Kdo adresu teď má; `null`, když ji ve firmě nemá nikdo. */
    public function customerId(): ?string
    {
        try {
            return app(PersonLookup::class)->byIdentifier($this->type, $this->value)?->id;
        } catch (InvalidIdentifier) {
            return null;
        }
    }

    /**
     * @throws InvalidIdentifier
     * @throws Rejection
     */
    public function handle(ActionContext $context): array
    {
        if ($context->actor->kind !== ActorKind::System) {
            throw new Rejection('system_required', 'Stížnost příjemce zapisuje jen systém z ověřeného webhooku poskytovatele.');
        }
        // Zámek adresy jako u přidání a odebrání; řádek se níž zamyká kvůli sloučení lidí. Kdo adresu má, se tak při zápisu nezmění.
        [$address] = PersonRecords::lockIdentifiers($context, [app(IdentifierTypes::class)->identify($this->type, $this->value)]);
        $changed = IdentifierComplaint::query()->firstOrCreate(
            ['fingerprint' => IdentifierFingerprint::of($context->companyId(), $address->type, $address->value)],
            ['complained_at' => now()],
        )->wasRecentlyCreated;

        $identifier = PersonIdentifier::query()->where('type', $address->type)->where('value_normalized', $address->value)->lockForUpdate()->first();
        if ($changed && $identifier !== null) {
            $context->record(PersonIdentifierComplained::class, $identifier->person_id, [
                'identifier_id' => $identifier->id,
                'type' => $identifier->type,
            ]);
        }

        return ['changed' => $changed];
    }
}
