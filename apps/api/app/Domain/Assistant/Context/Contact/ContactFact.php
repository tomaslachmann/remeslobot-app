<?php

namespace App\Domain\Assistant\Context\Contact;

use App\Domain\People\Billing\BillingDetails;
use App\Domain\People\Identifiers\PersonIdentifier;
use App\Domain\People\Person;
use App\Domain\Rooms\Outbound\PersonContact;

/**
 * Fakt `contact` (#1995): co Bára o člověku ví a neví a kudy mu jde psát, jedna definice pro tah zákazníka, složku
 * Hlídače i výsledek `get_person_contact`. Jen druhy a příznaky, žádné hodnoty: kontakt sám v kontextu tahu zákazníka
 * není (#804). Co s tím Bára udělá (doptá se, nic), rozhodne ona; kód nevybírá otázky ani nehlídá pole
 * (zakladatel 13. 12. 2026: „bara je proaktivni aqsistent tyhle veci ma delat“).
 *
 * - `reachable_channels`: kanály, kterými jde člověku teď napsat ({@see PersonContact::offer()}, totéž pravidlo jako
 *   odeslání; stejné jméno i zdroj nese nedoručená zpráva z #1984).
 * - `recorded`: druhy zapsaných kontaktů (každý jednou, podle abecedy), na které jde psát ({@see Person::reachableIdentifiers()}); druh v `recorded`,
 *   který v `reachable_channels` nemá kanál, je zapsaný, jen tudy zatím nic nechodí.
 * - `unverified`: druhy kontaktů, které člověk uvedl sám a nikdo je neověřil (#804); tentýž druh v `recorded`
 *   i v `unverified` je rozpor (dvě různé hodnoty).
 * - `billing`: které fakturační údaje u člověka jsou ({@see BillingDetails::of()}).
 * - `preferred_channel`: kanál, kterým chce dostávat, co mu zahajujeme (#1996); klíč chybí, když žádné přání nemá. Kanál
 *   mimo `reachable_channels` je přání, kterým mu zatím psát nejde.
 *
 * Kontakt nemá, když `recorded` i `unverified` jsou prázdné (dřív `has_contact`, {@see Person::hasContact()}). Totéž
 * pravidlo: `unverified_contacts` je bez kontaktu vždy `null`, prázdné pole nikdo neukládá (RecordUnverifiedContact,
 * AddPersonIdentifier, PeopleMergeStep).
 * Čte ve firmě z kontextu volajícího; `identifiers` načti předem.
 */
final readonly class ContactFact
{
    public function __construct(private PersonContact $contact) {}

    /**
     * @return array{reachable_channels: list<string>, recorded: list<string>, unverified: list<string>, billing: array{name: bool, address: bool, ico: bool, dic: bool}, preferred_channel?: string}
     */
    public function of(Person $person): array
    {
        $billing = BillingDetails::of($person);

        return [
            'reachable_channels' => $this->contact->offer($person->id)->channels,
            'recorded' => self::kinds($person->reachableIdentifiers()->map(fn (PersonIdentifier $identifier): string => $identifier->type)->all()),
            'unverified' => self::kinds(array_keys($person->unverified_contacts ?? [])),
            'billing' => ['name' => $billing->name !== null, 'address' => $billing->address !== null, 'ico' => $billing->ico !== null, 'dic' => $billing->dic !== null],
            ...($person->preferred_channel === null ? [] : ['preferred_channel' => $person->preferred_channel]),
        ];
    }

    /**
     * Druhy bez opakování, podle abecedy: stejný člověk dá stejný fakt bez ohledu na pořadí v databázi.
     *
     * @param  array<array-key, string>  $kinds
     * @return list<string>
     */
    private static function kinds(array $kinds): array
    {
        $unique = array_values(array_unique($kinds));
        sort($unique);

        return $unique;
    }
}
