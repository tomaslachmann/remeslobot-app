<?php

namespace App\Domain\Rooms\Outbound\Limits;

use App\Domain\Rooms\RoomMessage;
use App\Domain\Rooms\RoomsServiceProvider;
use App\Support\Registry\Named;

/**
 * Strop odchozích zpráv (#1128): každý je modul v podsložce `Limits` registrovaný pod
 * {@see RoomsServiceProvider::LIMITS}, dispečer se podle nich nevětví. Jméno je kód důvodu stažení
 * (`status_reason`) a zároveň kód výjimky: řemeslníkův souhlas „Poslat i tak“ uloží to jméno do
 * `limit_waiver` zprávy a dispečer pak strop se stejným jménem pro tento jediný pokus přeskočí.
 * Nový strop tedy nepotřebuje nový sloupec ani větev.
 */
interface OutboundLimit extends Named
{
    /** Je strop pro `$message` dnes (`$localDate`, den firmy) vyčerpaný? Volá se pod zámkem místnosti. */
    public function reached(RoomMessage $message, string $localDate): bool;

    /** Jméno otázky řemeslníkovi po stažení nad stropem, nebo `null`, když se nikdo neptá. */
    public function question(): ?string;
}
