<?php

namespace App\Domain\Ai\Spending;

use App\Domain\Ai\Internal\Spending\SpendAlarms;

/**
 * Alarmy provozovateli ke stropům útraty pro moduly mimo port modelu (#1120). Alarmy útraty jsou
 * na jednom místě ve vnitřku modulu ({@see SpendAlarms}); tady je jen jejich veřejný vstup.
 */
final class SpendCapAlarms
{
    /**
     * Firma dosáhla tvrdého stropu útraty za měsíc; pro firmu a měsíc nejvýš jeden alarm.
     *
     * @param  string  $month  první den měsíce firmy (`Y-m-d`)
     */
    public static function hardCapReached(string $companyId, string $month, int $hellers): void
    {
        SpendAlarms::hardCapReached($companyId, $month, $hellers);
    }
}
