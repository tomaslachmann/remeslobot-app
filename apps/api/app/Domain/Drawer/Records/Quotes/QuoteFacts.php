<?php

namespace App\Domain\Drawer\Records\Quotes;

use App\Domain\Company\Company;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\Drawer\Records\AppOnly;
use App\Domain\Drawer\Records\Documents\DocumentDateKind;
use App\Domain\Drawer\Records\RecordAddress;
use App\Domain\Drawer\Records\RecordRow;
use App\Domain\Events\EventLog;
use App\Domain\Jobs\Job;
use App\Domain\Quotes\Events\QuoteAccepted;
use App\Domain\Quotes\Events\QuoteDeclined;
use App\Domain\Quotes\Pdf\RenderedQuotePdf;
use App\Domain\Quotes\Quote;
use App\Domain\Quotes\QuoteRevision;
use App\Domain\Quotes\SentQuotes;
use App\Support\Time\IsoTimeRange;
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
        public bool $pdfReady,
        public ?string $acceptedAt,
        public ?string $declinedAt,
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

        $ready = RenderedQuotePdf::ready(array_values(array_map(fn (QuoteRevision $revision) => $revision->id, $sent)));
        $log = app(EventLog::class);
        $accepted = $log->latestOf(QuoteAccepted::class, $ids);
        $declined = $log->latestOf(QuoteDeclined::class, $ids);
        $timezone = Company::current()->timezone;

        $facts = [];
        foreach ($quotes as $quote) {
            $newest = $latest[$quote->id] ?? throw new LogicException("Nabídka {$quote->id} nemá žádnou verzi.");
            $shown = $sent[$quote->id] ?? $newest;
            $job = $jobs[$quote->job_id] ?? null;
            // Po novém odeslání už odmítnutí starší verze nepatří k zobrazené nabídce.
            $accept = $accepted[$quote->id] ?? null;
            $decline = $declined[$quote->id] ?? null;
            $facts[$quote->id] = new self(
                $quote,
                $job->title ?? '',
                $job->customer_person_id ?? null,
                $job?->customer?->shownName(),
                $shown,
                $newest->id !== $shown->id,
                QuoteRevision::customerState($quote->state, $shown->validUntil(), $today) === Quote::LAPSED,
                in_array($shown->id, $ready, true),
                $quote->state === Quote::ACCEPTED && $accept !== null && $accept->payload['revision_id'] === $shown->id ? IsoTimeRange::instantIn($accept->occurredAt, $timezone) : null,
                $quote->state === Quote::DECLINED && $decline !== null && $decline->payload['revision_id'] === $shown->id ? IsoTimeRange::instantIn($decline->occurredAt, $timezone) : null,
            );
        }

        return $facts;
    }

    /** „Jan Novák, 8 470 Kč s DPH, platí do 2026-12-05“; propadlá „platnost skončila 2026-12-05“; platnost jen u konceptu a odeslané nabídky. Chybějící údaj se vynechá. */
    public function summary(): string
    {
        $validity = $this->validity();
        $text = $validity === null ? null : ($validity['kind'] === DocumentDateKind::Lapsed->value ? 'platnost skončila ' : 'platí do ').$validity['day'];

        return self::joined([$this->undated(), $text]);
    }

    /** „Jan Novák, 8 470 Kč s DPH“: věta bez data, které aplikace říká sama ({@see forApp()}). */
    public function undated(): string
    {
        return self::joined([$this->customerName, $this->shown->spokenPayable() ?? $this->payableWithoutTax()]);
    }

    /**
     * Řádek pro aplikaci: věta bez data a datum zvlášť, aby seznam i detail ukazovaly den jedním formátem a aplikace
     * žádný text neparsovala (#2066).
     *
     * `sent_at` je okamžik odeslání verze, kterou zákazník vidí (stejný zdroj jako `sent_at` detailu nabídky), `null` u konceptu;
     * zůstává i po odpovědi zákazníka, takže z něj jde odvodit krok „nabídka odeslána“ v historii zakázky.
     *
     * @return array{summary: string, date: array{kind: value-of<DocumentDateKind>, day: string}|null, sent_at: string|null, revision_no: int, pdf_revision_id?: string, accepted_at?: string, declined_at?: string}
     */
    public function forApp(): array
    {
        $sent = $this->shown->sent_at;

        return [
            'summary' => $this->undated(),
            'date' => $this->validity(),
            'revision_no' => $this->shown->revision_no,
            ...($this->pdfReady ? ['pdf_revision_id' => $this->shown->id] : []),
            ...($this->acceptedAt === null ? [] : ['accepted_at' => $this->acceptedAt]),
            ...($this->declinedAt === null ? [] : ['declined_at' => $this->declinedAt]),
            'sent_at' => $sent === null ? null : IsoTimeRange::instantIn($sent, Company::current()->timezone),
        ];
    }

    /** „Nabídka: Pokládka vinylu“, pod ní zákazník, částka a platnost. Jediná definice řádku nabídky pro druh `quotes` i pohled „Vše“ (#2066). */
    public function row(): RecordRow
    {
        return new RecordRow(
            new RecordAddress(QuotesRecordKind::NAME, $this->quote->id),
            'Nabídka: '.$this->jobTitle,
            $this->summary(),
            $this->quote->created_at?->toImmutable()->setTimezone(Company::current()->timezone->name),
            $this->quote->state,
            document: AppOnly::each($this->forApp()),
        );
    }

    /**
     * Platnost se říká jen u nabídky, která ještě může platit (koncept, odeslaná): přijatá, odmítnutá ani stažená „platí
     * do“ nemá. Propadlá má platnost skončenou.
     *
     * @return array{kind: value-of<DocumentDateKind>, day: string}|null
     */
    private function validity(): ?array
    {
        $until = $this->shown->valid_until;
        if ($until === null || ! in_array($this->quote->state, [Quote::DRAFT, Quote::SENT], true)) {
            return null;
        }

        return ['kind' => ($this->lapsed ? DocumentDateKind::Lapsed : DocumentDateKind::ValidUntil)->value, 'day' => $until];
    }

    /** @param  list<string|null>  $parts */
    private static function joined(array $parts): string
    {
        return implode(', ', array_filter($parts, fn (?string $part) => $part !== null && $part !== ''));
    }

    /** Částka bez věty o dani, když o dani nejde říct pravdivou větu ({@see QuoteRevision::spokenPayable()}); `null`, když verze částku nemá. */
    private function payableWithoutTax(): ?string
    {
        $payable = $this->shown->totals['payable'] ?? null;

        return is_int($payable) ? SpokenAmount::of($payable, $this->shown->currency) : null;
    }
}
