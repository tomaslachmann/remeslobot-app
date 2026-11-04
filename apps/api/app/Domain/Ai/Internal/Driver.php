<?php

namespace App\Domain\Ai\Internal;

use App\Domain\Ai\Effort;
use App\Domain\Ai\Model;
use App\Domain\Ai\ModelFailed;
use App\Domain\Ai\Thinking;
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

    /**
     * Umí model z konfigurace přemýšlení `$thinking` s úsilím `$effort`? Bez přihlašovacích
     * údajů a bez sítě: kontrolu režimů při startu aplikace (#345) nesmí shodit chybějící klíč,
     * ten selže až ve volání.
     *
     * @throws ModelFailed když model kombinaci neumí
     */
    public function assertSupports(Thinking $thinking, ?Effort $effort): void;
}
