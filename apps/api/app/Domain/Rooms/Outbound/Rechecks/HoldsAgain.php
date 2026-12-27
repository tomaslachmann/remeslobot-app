<?php

namespace App\Domain\Rooms\Outbound\Rechecks;

use App\Domain\Rooms\Outbound\Actions\RequeueMessage;
use App\Domain\Rooms\Outbound\Returned\ReturnedChanges;
use App\Domain\Rooms\RoomMessage;

/**
 * Přeověření, u kterého „dnes zase platí“ po vrácené změně ({@see ReturnedChanges}) není totéž co
 * {@see Recheck::stillValid()} před odesláním: zprávu zastavilo rozhodnutí řemeslníka, které před novým souhlasem platí
 * dál, a přitom ho vrácená změna vzala zpět. Jádro se podle přeověření nevětví, jen se zeptá, jestli tuhle odpověď má
 * ({@see Rechecks::holdsAgain()}); stejně se ptá nový pokus po souhlasu ({@see RequeueMessage}) a větu dá na kartu.
 */
interface HoldsAgain extends Recheck
{
    /** Věta, když to, co zpráva říká, neplatí a přesnější důvod není. TODO(#746): text pro model bez evalu. */
    public const string STALE = 'Neodešla, protože to, co říká, mezitím přestalo platit.';

    /**
     * Proč by stažená zpráva `$message` neodešla ani s novým souhlasem řemeslníka, větou pro kartu; `null`, když by
     * odešla. Čte ve firmě z kontextu volajícího.
     */
    public function whyNotAgain(RoomMessage $message): ?string;
}
