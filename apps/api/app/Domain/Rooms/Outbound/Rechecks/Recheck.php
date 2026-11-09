<?php

namespace App\Domain\Rooms\Outbound\Rechecks;

use App\Domain\Rooms\RoomMessage;
use App\Domain\Rooms\RoomsServiceProvider;
use App\Support\Registry\Named;

/**
 * Přeověření zahajované zprávy těsně před odesláním (rozhodnutí zakladatele 3. 11. 2026,
 * bod 6): platí ještě, nebo ji mezitím něco předběhlo (zákazník napsal, zaplatil)? Každé je
 * modul v podsložce `Rechecks` registrovaný pod {@see RoomsServiceProvider::RECHECKS} v modulu,
 * kterému patří (platba přibude s doklady); dispečer se podle nich nevětví. Jméno je kód
 * důvodu, proč zpráva neodešla. U potvrzené zprávy (`confirmed_at`) modul počítá jen události
 * po souhlasu řemeslníka: o starších už rozhodl (#685).
 */
interface Recheck extends Named
{
    /** Běží v kontextu firmy nad zprávou zamčenou do konce transakce. */
    public function stillValid(RoomMessage $message): bool;

    /**
     * Zeptat se u opakovaného pokusu řemeslníka „Poslat i tak?“. `false`, když by zpráva odejít
     * nemohla ani s jeho souhlasem: přeověření by ji stáhlo znovu.
     */
    public function askOnRetry(): bool;
}
