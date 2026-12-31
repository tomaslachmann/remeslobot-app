<?php

namespace App\Domain\Rules\Kinds;

use App\Domain\Company\Persona\TradesmanAddress;

/**
 * Druh, u kterého po konci dohody může platit totéž co s ní, takže „přestanu se řídit … pak platí …“ by řemeslníka mátlo
 * (#2538: zrušené „nechystej“ přípravu balíku nezapne).
 */
interface EndsInOwnWords extends RuleKind
{
    /**
     * Celý text karty zrušení dohody s parametry `$params`; `null`, když ji řekne společná karta.
     *
     * @param  array<string, mixed>  $params
     */
    public function endText(array $params, TradesmanAddress $address): ?string;
}
