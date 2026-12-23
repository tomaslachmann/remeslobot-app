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
 * ({@see SentQuotes::newestOfJob()}). Částka přijaté nabídky je k úhradě z verze, kterou zákazník přijal
 * ({@see SentQuotes::acceptedOfJob()}), v haléřích s DPH.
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
        return self::ofJobs([$jobId], $today)[$jobId] ?? null;
    }

    /**
     * {@see self::of()} pro celou stránku zakázek naráz: počet dotazů nezávisí na počtu zakázek.
     *
     * @param  list<string>  $jobIds
     * @return array<string, self> podle ID zakázky; zakázka bez odeslané nabídky chybí
     *
     * @throws Rejection když se součet nevejde do `bigint`
     */
    public static function ofJobs(array $jobIds, LocalDate $today): array
    {
        $accepted = SentQuotes::acceptedOfJobs($jobIds);
        $quotes = array_map(function (array $revisions): self {
            $whole = array_values(array_filter(array_map(self::payable(...), $revisions), is_int(...)));

            return new self((string) array_key_last($revisions), count($whole) === count($revisions) ? ExactAmount::sum($whole) : null, Quote::ACCEPTED);
        }, $accepted);
        foreach (SentQuotes::newestOfJobs(array_values(array_diff($jobIds, array_keys($accepted))), $today) as $jobId => $newest) {
            $quotes[$jobId] = new self($newest['revision']->quote_id, self::payable($newest['revision']), $newest['state']);
        }

        return $quotes;
    }

    private static function payable(QuoteRevision $revision): ?int
    {
        $payable = $revision->totals['payable'] ?? null;

        return is_int($payable) ? $payable : null;
    }
}
