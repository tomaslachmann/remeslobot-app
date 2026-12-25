<?php

namespace App\Domain\Rooms\Outbound\Rechecks;

use App\Domain\Rooms\Outbound\Returned\ReturnedMessages;
use App\Domain\Rooms\RoomMessage;

/**
 * Přeověření, u kterého „dnes zase platí“ po vrácené změně ({@see ReturnedMessages}) není totéž co
 * {@see Recheck::stillValid()} před odesláním: zprávu zastavilo rozhodnutí řemeslníka, které před novým souhlasem platí
 * dál, a přitom ho vrácená změna vzala zpět. Jádro se podle přeověření nevětví, jen se zeptá, jestli tuhle odpověď má
 * ({@see Rechecks::holdsAgain()}).
 */
interface HoldsAgain extends Recheck
{
    /** Odešla by stažená zpráva `$message` s novým souhlasem řemeslníka? Čte ve firmě z kontextu volajícího. */
    public function holdsAgain(RoomMessage $message): bool;
}
