<?php

namespace App\Domain\Drawer\Records\Quotes;

use App\Domain\Company\Company;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\Jobs\Job;
use App\Domain\Quotes\Quote;
use App\Domain\Quotes\QuoteRevision;
use App\Domain\Quotes\SentQuotes;
use LogicException;

/**
 * Co druh `quotes` o nabídce ví: zakázka a zákazník, verze, kterou zákazník vidí (poslední odeslaná, jinak koncept),
 * jestli nad ní leží neodeslaná úprava a jestli jí propadla platnost. Částky a platnost jsou ze snímku verze, nic se
 * nepočítá znovu. Načítá se naráz pro celou stránku, ne dotazem na každý řádek.
 */
final readonly class QuoteFacts
{
    public function __construct(
        public Quote $quote,
        public string $jobTitle,
        public ?string $customerId,
        public ?string $customerName,
        public QuoteRevision $shown,
        public bool $unsentChanges,
        public bool $lapsed,
    ) {}

    /**
     * Fakta nabídek ve firmě z `CompanyContext::run()` (RLS).
     *
     * @param  list<Quote>  $quotes
     * @return array<string, self> podle ID nabídky
     */
    public static function load(array $quotes): array
    {
        if ($quotes === []) {
            return [];
        }
        $ids = array_map(fn (Quote $quote) => $quote->id, $quotes);
        $jobs = Job::query()->with('customer.identifiers')->whereIn('id', array_values(array_unique(array_map(fn (Quote $quote) => $quote->job_id, $quotes))))->get()->keyBy('id');
        $latest = QuoteRevision::query()->select('quote_revisions.*')->distinct('quote_id')->whereIn('quote_id', $ids)->orderBy('quote_id')->orderByDesc('revision_no')->get()->keyBy('quote_id');
        $sent = SentQuotes::latestOf($ids);
        $today = Company::current()->today();

        $facts = [];
        foreach ($quotes as $quote) {
            $newest = $latest[$quote->id] ?? throw new LogicException("Nabídka {$quote->id} nemá žádnou verzi.");
            $shown = $sent[$quote->id] ?? $newest;
            $job = $jobs[$quote->job_id] ?? null;
            $facts[$quote->id] = new self(
                $quote,
                $job->title ?? '',
                $job->customer_person_id ?? null,
                $job?->customer?->shownName(),
                $shown,
                $newest->id !== $shown->id,
                QuoteRevision::customerState($quote->state, $shown->validUntil(), $today) === Quote::LAPSED,
            );
        }

        return $facts;
    }

    /** „Jan Novák, 8 470 Kč s DPH, platí do 2026-12-05“; propadlá „platnost skončila 2026-12-05“; platnost jen u konceptu a odeslané nabídky. Chybějící údaj se vynechá. */
    public function summary(): string
    {
        $payable = $this->shown->spokenPayable() ?? $this->payableWithoutTax();
        $until = $this->shown->valid_until;
        // Platnost se říká jen u nabídky, která ještě může platit: přijatá, odmítnutá ani stažená „platí do“ nemá.
        $open = in_array($this->quote->state, [Quote::DRAFT, Quote::SENT], true);
        $validity = $until === null || ! $open ? null : ($this->lapsed ? "platnost skončila {$until}" : "platí do {$until}");

        return implode(', ', array_filter([$this->customerName, $payable, $validity], fn (?string $part) => $part !== null && $part !== ''));
    }

    /** Částka bez věty o dani, když o dani nejde říct pravdivou větu ({@see QuoteRevision::spokenPayable()}); `null`, když verze částku nemá. */
    private function payableWithoutTax(): ?string
    {
        $payable = $this->shown->totals['payable'] ?? null;

        return is_int($payable) ? SpokenAmount::of($payable, $this->shown->currency) : null;
    }
}
