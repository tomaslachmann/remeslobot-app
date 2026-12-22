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
use App\Domain\People\Identifiers\PersonIdentifier;
use App\Domain\People\Person;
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
 * Akce bere jen otisk adresy ({@see IdentifierFingerprint}) a ve výsledku nemá člověka: po výmazu nesmí po stížnosti
 * zbýt čitelná adresa ani odkaz na člověka, a to ani v záznamu příkazu (ADR 0040).
 */
final readonly class RecordIdentifierComplaint implements Action, ConcernsCustomer, ConfirmUntilGranted, WithoutArea
{
    public function __construct(public string $fingerprint) {}

    /** Kdo adresu teď má; `null`, když ji ve firmě nemá nikdo. */
    public function customerId(): ?string
    {
        return PersonIdentifier::byFingerprint($this->fingerprint)?->person_id;
    }

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        if ($context->actor->kind !== ActorKind::System) {
            throw new Rejection('system_required', 'Stížnost příjemce zapisuje jen systém z ověřeného webhooku poskytovatele.');
        }
        $changed = IdentifierComplaint::query()->firstOrCreate(
            ['fingerprint' => $this->fingerprint],
            ['complained_at' => now()],
        )->wasRecentlyCreated;

        // Zámek řádku kvůli souběžnému sloučení lidí a odebrání. Kdo adresu přidá souběžně, má ji zablokovanou taky, jen bez události.
        $holder = PersonIdentifier::byFingerprint($this->fingerprint);
        $identifier = $holder === null ? null : PersonIdentifier::query()->whereKey($holder->id)->lockForUpdate()->first();
        if ($changed && $identifier !== null) {
            $context->record(PersonIdentifierComplained::class, $identifier->person_id, [
                'identifier_id' => $identifier->id,
                'type' => $identifier->type,
            ]);
        }

        return ['changed' => $changed];
    }
}
