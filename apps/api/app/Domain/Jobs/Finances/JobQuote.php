<?php

namespace App\Domain\Jobs\Finances;

use App\Domain\Actions\Rejection;
use App\Domain\Documents\Totals\ExactAmount;
use App\Domain\Quotes\Quote;
use App\Domain\Quotes\QuoteRevision;
use App\Domain\Quotes\SentQuotes;
use App\Support\Time\LocalDate;

/**
 * Nabídka zakázky do dlaždice „Nabídka“ v hlavičce detailu (#1526, rozhodnutí zakladatele 23. 12. 2026: „Součet
 * přijatých, jinak poslední odeslaná“). Má-li zakázka přijaté nabídky, je částka jejich součet a stav `accepted`:
 * přijatá hlavní nabídka s přijatou vícepracemi dá obojí dohromady a pozdější odeslaná, odmítnutá ani stažená nabídka
 * ji z hlavičky nevytlačí. Bez přijaté nabídky je to naposledy založená z odeslaných se stavem, jak ho vidí zákazník
 * ({@see SentQuotes::newestOfJob()}). Částka je k úhradě z poslední odeslané verze (přijatou nabídku znovu poslat
 * nejde, takže je to verze, kterou zákazník přijal), v haléřích s DPH.
 */
final readonly class JobQuote
{
    /**
     * @param  string  $quoteId  nabídka, na kterou hlavička vede: u součtu naposledy založená z přijatých
     * @param  int|null  $payable  haléře; `null`, když některá ze započtených verzí částku nemá (neúplný součet by lhal)
     * @param  string  $state  stav z pohledu zákazníka; u součtu přijatých vždy `accepted`
     */
    private function __construct(public string $quoteId, public ?int $payable, public string $state) {}

    /**
     * `null`, dokud zakázce žádná nabídka neodešla.
     *
     * @throws Rejection když se součet nevejde do `bigint`
     */
    public static function of(string $jobId, LocalDate $today): ?self
    {
        $accepted = array_column(array_filter(SentQuotes::factsOfJob($jobId, $today), fn (array $quote) => $quote['state'] === Quote::ACCEPTED), 'id');
        if ($accepted === []) {
            $newest = SentQuotes::newestOfJob($jobId, $today);

            return $newest === null ? null : new self($newest['revision']->quote_id, self::payable($newest['revision']), $newest['state']);
        }
        $amounts = array_map(self::payable(...), array_values(SentQuotes::latestOf($accepted)));
        $whole = array_values(array_filter($amounts, is_int(...)));

        return new self($accepted[array_key_last($accepted)], count($whole) === count($accepted) ? ExactAmount::sum($whole) : null, Quote::ACCEPTED);
    }

    private static function payable(QuoteRevision $revision): ?int
    {
        $payable = $revision->totals['payable'] ?? null;

        return is_int($payable) ? $payable : null;
    }
}
