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
     * @param  string|null  $id  ID modelu; `null` = model z konfigurace (`ai.model`)
     *
     * @throws ModelFailed když konfigurace ovladače nestačí (např. chybí klíč)
     */
    public function model(?string $id = null): Model;

    /**
     * Umí model přemýšlení `$thinking` s úsilím `$effort`? Jen podle ID modelu: bez
     * přihlašovacích údajů, bez sítě a bez konfigurace, kterou potřebuje až volání (disk obrázků,
     * limit tokenů). Kontrolu režimů při startu aplikace (#345) nesmí shodit chybějící klíč ani
     * chybný disk, ty selžou až ve volání.
     *
     * @param  string|null  $id  ID modelu; `null` = model z konfigurace (`ai.model`)
     *
     * @throws ModelFailed když model kombinaci neumí
     */
    public function assertSupports(Thinking $thinking, ?Effort $effort, ?string $id = null): void;
}
