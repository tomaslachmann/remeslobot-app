<?php

namespace App\Domain\Rooms\Outbound;

use App\Domain\Actions\Actor;
use App\Domain\People\Person;
use App\Domain\Rooms\RoomCustomer;

/**
 * Jediná definice „zákazníkovi teď je kudy napsat“ (#1599, #1602) pro karty se zprávou za řemeslníka: nabídku termínu
 * (`offer_appointment`), přesun (`reschedule_appointment`), kartu se zrušením termínu, zprávu z věty
 * (`draft_customer_message`), zrušení termínu bez zprávy, které bez kanálu zákazník stejně dostat nemůže, i zprávu, kterou
 * Bára zahajuje sama z myšlení (#1936, {@see self::openForSubject()}).
 * Dosažitelnost je dosažitelnost člověka ({@see PersonContact::offer()}): člověk, který psal, kanálem své místnosti,
 * kdo ještě nenapsal, na zapsaný kontakt (#1926, zakladatel 11. 12. 2026: „vzdy poslat na kontakt to nedava smysl
 * jinak.“). Čte ve firmě volajícího (RLS).
 */
final readonly class ReachableRoom
{
    public function __construct(private PersonContact $contact) {}

    /** Jde člověku `$personId` teď napsat? */
    public function reaches(?string $personId): bool
    {
        return $personId !== null && $this->contact->offer($personId)->replyChannel !== null;
    }

    /**
     * Místnost, kudy člověku `$personId` teď napsat, jako předmět karty se zprávou; když ji ještě nemá, založí ji
     * pod klíčem `$idempotencyKey` ({@see PersonContact::room()}). `null`, když mu napsat nejde.
     */
    public function open(Actor $actor, ?string $personId, string $idempotencyKey): ?string
    {
        return $personId !== null && $this->reaches($personId) ? $this->contact->room($actor, $personId, $idempotencyKey) : null;
    }

    /**
     * Místnost člověka `$person`, kam mu psát (tlačítko „Napsat“ v profilu a nástroj `open_person_room`, #1992): jediné
     * pravidlo „má místnost, ta; jinak ji založ, když mu jde napsat“. Člověk s místností ji dostane vždy, i kdyby mu
     * teď nešlo psát (to řeší až odeslání). Bez místnosti důvod z {@see self::refusalOf()}: bez kontaktu `NO_CONTACT`, s kontaktem,
     * na který teď nejde doručit, `UNREACHABLE`; místnost v obou případech nevznikne. Hromadně načti `identifiers` předem.
     */
    public function forPerson(Actor $actor, Person $person, string $idempotencyKey): PersonRoom
    {
        $room = RoomCustomer::roomIdOfPerson($person->id);
        if ($room === null && $person->hasContact()) {
            $room = $this->open($actor, $person->id, $idempotencyKey);
        }

        return $room === null ? PersonRoom::refused(self::refusalOf($person)) : PersonRoom::room($room);
    }

    /**
     * Proč člověku `$person`, kterému teď není kudy psát, napsat nejde: jediné rozlišení „nemá žádný kontakt“
     * (`NO_CONTACT`) proti „kontakt má, ale teď na něj nejde psát“ (`UNREACHABLE`; zakladatel 11. 12. 2026: „vzdy
     * poslat na kontakt to nedava smysl jinak.“, #2035). Bez člověka (sloučený, smazaný) `NO_CONTACT`. Hromadně načti
     * `identifiers` předem.
     *
     * @return PersonRoom::NO_CONTACT|PersonRoom::UNREACHABLE
     */
    public static function refusalOf(?Person $person): string
    {
        return $person?->hasContact() === true ? PersonRoom::UNREACHABLE : PersonRoom::NO_CONTACT;
    }

    /**
     * Totéž jako {@see self::open()} pro zprávu, kterou Bára zahajuje sama z myšlení (#1936), člověku `$personId`
     * ze subjektu tahu ve firmě `$companyId`. Místnost zakládá systém, ne aktér tahu: parťák myšlení stojí na straně
     * zákazníka a `OpenPersonRoom` (`CustomerNever`) by mu ji odmítl. Člověka určuje volající ze subjektu tahu (spouštěč),
     * ne model; prázdná místnost nemá dopad ven a zprávu do ní pustí až hranice odchozích zpráv pod aktérem tahu se
     * všemi pravidly. Nástroje řemeslníka, kde člověka volí model, dál zakládají přes {@see self::open()} pod svým aktérem.
     */
    public function openForSubject(string $companyId, ?string $personId, string $idempotencyKey): ?string
    {
        return $this->open(Actor::system($companyId), $personId, $idempotencyKey);
    }
}
