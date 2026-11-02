<?php

namespace App\Domain\Ai\Internal;

use App\Domain\Ai\Model;
use App\Domain\Ai\ModelFailed;
use App\Support\Registry\Named;

/**
 * Ovladač modelu: sestaví adaptér z konfigurace. Každý ovladač leží u svého transportu
 * a registruje se v {@see Drivers}; `config/ai.php` (`driver`) vybírá podle jména a nikdo
 * se podle ovladače nevětví. Jméno je v `config/ai.php` (`driver`).
 */
interface Driver extends Named
{
    /**
     * @throws ModelFailed když konfigurace ovladače nestačí (např. chybí klíč)
     */
    public function model(): Model;
}
