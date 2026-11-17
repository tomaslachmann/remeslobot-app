<?php

namespace App\Domain\Ai\Spending;

use App\Domain\Ai\Internal\Spending\CompanySpendDay;
use App\Support\Time\LocalDate;

/**
 * Útrata firmy za model v kalendářním měsíci v pásmu firmy, v haléřích (stropy útraty, návrh §1.6,
 * #1118). Útrata firmy ({@see CompanySpendDay}) se sečte za každý den firmy přes všechny režimy
 * a každý den se převede svým kurzem ({@see SpendConversion}).
 *
 * Jen krátké čtení v kontextu firmy (`CompanyContext::run`), žádné volání ven. Dnešek jde do
 * vyhlášení lístku kurzem předchozího dne, takže výsledek je předběžný: volající ho neukládá.
 */
final readonly class MonthlySpend
{
    public function __construct(private SpendConversion $conversion) {}

    /**
     * Útrata firmy od prvního dne měsíce `$today` do `$today` (den firmy) včetně.
     *
     * @throws ExchangeRateMissing do některého dne neznáme žádný kurz (alarm už odešel)
     */
    public function hellers(string $companyId, LocalDate $today): int
    {
        $first = $today->firstOfMonth();
        /** @var array<string, int|string> $days */
        $days = CompanySpendDay::query()
            ->where('company_id', $companyId)
            ->whereBetween('local_date', [(string) $first, (string) $today])
            ->groupBy('local_date')
            // Den s nulovou útratou (třeba volání bez usage) kurz nepotřebuje: bez kurzu by jinak vyhodil chybu.
            ->havingRaw('sum(cost_microusd) > 0')
            ->selectRaw('local_date, sum(cost_microusd) as cost_microusd')
            ->pluck('cost_microusd', 'local_date')
            ->all();

        $hellers = 0;
        foreach ($days as $day => $microUsd) {
            $hellers += $this->conversion->hellers((int) $microUsd, LocalDate::fromString((string) $day));
        }

        return $hellers;
    }
}
