<?php

namespace App\Domain\Assistant\Context\Dossier\OpenItems\Quotes;

use App\Domain\Assistant\Context\Dossier\OpenItems\Appointments\SubjectJobs;
use App\Domain\Assistant\Context\Dossier\OpenItems\OpenItemSource;
use App\Domain\Assistant\Context\Dossier\Subjects\DossierSubject;
use App\Domain\Company\Company;
use App\Domain\CustomerPortal\Openings\Quotes\QuoteOpened;
use App\Domain\Events\EventLog;
use App\Domain\Quotes\Quote;
use App\Domain\Quotes\QuoteRevision;
use App\Domain\Quotes\SentQuotes;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\LocalDate;
use Carbon\CarbonImmutable;

/**
 * Odeslané nabídky, které čekají na zákazníka (#1533, story #47 UC-6): kdy a kterou verzi řemeslník poslal, do kdy
 * platí a jestli ji zákazník v portálu otevřel ({@see QuoteOpened}, #1538). Podle nich Bára sama posoudí, jestli
 * a kdy se zákazníkovi připomenout (urgence #56) nebo řemeslníkovi něco říct; kód jen dodá fakta (ADR 0044), lhůtu
 * nepočítá. Hlídač druh záznamu `quotes` číst nesmí (finance jen vlastník), proto jsou nabídky tady jako doklady.
 *
 * Jen stav `sent` ({@see SentQuotes::awaiting()}): přijatá, odmítnutá i stažená nabídka ze složky zmizí, prošlá platnost
 * je `lapsed` a nabídka zůstává (zákazník se na ni může ptát). Částka k úhradě je ze snímku odeslané verze v haléřích
 * tak, jak ji verze nese, nic se nepočítá. U zakázky její nabídky, u člověka nabídky jeho otevřených zakázek
 * ({@see SubjectJobs}), u firmy (porada) celé firmy; od nejstaršího odeslání, nejvýš `$limit`.
 *
 * `opened` říká, jestli zákazník nabídku otevřel; viděl-li jen starší verzi než poslední odeslanou, nese
 * `opened_revision_no` (smluvní čtení z {@see QuoteOpened}).
 *
 * @phpstan-import-type Focus from DossierSubject
 */
final readonly class QuoteItems implements OpenItemSource
{
    public const string NAME = 'open_quotes';

    public function __construct(private SubjectJobs $jobs, private EventLog $events) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function of(array $focus, CarbonImmutable $now, int $limit): array
    {
        $quotes = SentQuotes::awaiting(isset($focus['company_wide']) ? null : $this->jobs->ids($focus), $limit);
        if ($quotes === []) {
            return [];
        }
        $timezone = Company::current()->timezone;
        $today = $timezone->localDate($now);
        $opened = $this->events->latestOf(QuoteOpened::class, array_map(fn (array $quote) => $quote['id'], $quotes));

        return array_map(function (array $quote) use ($timezone, $today, $opened): array {
            $payable = $quote['totals']['payable'] ?? null;
            $open = $opened[$quote['id']] ?? null;
            $seen = $open?->payload['revision_no'] ?? null;

            return [
                'quote_id' => $quote['id'],
                'job_id' => $quote['job_id'],
                'revision_no' => $quote['number'],
                'sent_at' => IsoTimeRange::instantIn($quote['sent_at'], $timezone),
                'days_since_sent' => self::days($timezone->localDate($quote['sent_at']), $today),
                'valid_until' => $quote['valid_until'] === null ? null : (string) $quote['valid_until'],
                ...(QuoteRevision::customerState(Quote::SENT, $quote['valid_until'], $today) === Quote::LAPSED ? ['lapsed' => true] : []),
                ...(is_int($payable) ? ['payable_hellers' => $payable] : []),
                'currency' => $quote['currency'],
                'opened' => $open !== null,
                ...($open === null ? [] : ['opened_at' => IsoTimeRange::instantIn($open->occurredAt, $timezone)]),
                ...(is_int($seen) && $seen !== $quote['number'] ? ['opened_revision_no' => $seen] : []),
            ];
        }, $quotes);
    }

    private static function days(LocalDate $from, LocalDate $to): int
    {
        return intdiv($to->utcMidnight() - $from->utcMidnight(), 86400);
    }
}
