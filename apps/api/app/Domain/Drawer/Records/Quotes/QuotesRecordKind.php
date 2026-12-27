<?php

namespace App\Domain\Drawer\Records\Quotes;

use App\Domain\Actions\Actor;
use App\Domain\Company\Company;
use App\Domain\Company\CompanyRoles;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\Documents\Totals\SpokenPercent;
use App\Domain\Drawer\Records\CarriesMoney;
use App\Domain\Drawer\Records\FilterSchema;
use App\Domain\Drawer\Records\Jobs\JobFilter;
use App\Domain\Drawer\Records\Jobs\JobsRecordKind;
use App\Domain\Drawer\Records\KeptFromReading;
use App\Domain\Drawer\Records\OwnerOnly;
use App\Domain\Drawer\Records\People\PeopleRecordKind;
use App\Domain\Drawer\Records\RecordAddress;
use App\Domain\Drawer\Records\RecordKind;
use App\Domain\Drawer\Records\RecordPage;
use App\Domain\Drawer\Records\RecordQuery;
use App\Domain\Drawer\Records\RecordRow;
use App\Domain\Drawer\Records\TextQuery;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobCustomer;
use App\Domain\People\PersonSearch;
use App\Domain\Quotes\Quote;
use App\Domain\Quotes\QuoteRevision;
use App\Support\Time\IsoTimeRange;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use LogicException;
use WeakMap;

/**
 * Druh záznamu `quotes` (#47): nabídky zakázek se stavem, aby Bára věděla, co řemeslník zákazníkovi nabídl, za kolik
 * a jestli to platí. Hledá se v názvu zakázky a jménu jejího zákazníka; filtruje se podle zákazníka, zakázky a stavu
 * ({@see Quote::STATES}). Řádek i detail ukazují verzi, kterou zákazník vidí (poslední odeslanou, jinak koncept),
 * a částky a platnost jsou z jejího snímku ({@see QuoteFacts}); `lapsed` říká, že odeslané nabídce uplynula platnost
 * ({@see QuoteRevision::lapsedOn()}), uložený stav se tím nemění.
 *
 * Detail nese všechny verze (`revisions`: číslo, částka, odesláno, přijato; {@see QuoteVersions}) a příběh z událostí
 * nabídky (`story`; {@see QuoteStory}); hlavička a položky jsou dál verze, kterou zákazník vidí. Hledat jde i v období
 * vzniku nabídky ({@see RecordQuery::period()}).
 *
 * Nabídka nese částky ({@see CarriesMoney}): tah, který ji přečetl, jde přes kontrolu částek (#850, rozhodnutí orchestrátora
 * k review #2092: doklad s částkami, pravidlo jednou).
 *
 * Nabídky čte jen vlastník jako ostatní peníze (zakladatel 9. 11. 2026: „Finance jen majitel“): členovi i Hlídači
 * registr čtení odmítne s důvodem ({@see OwnerOnly}); `excluded()` je pojistka. Zákazník šuplík nečte vůbec.
 *
 * TODO(#1516): hledání řadí od nejnovější, ne podle shody (stejně jako u faktur).
 * Důvod odmítnutí z portálu (#1542) je volný text zákazníka: detail ho nese zvlášť jako `decline_customer_words`, ať
 * Bára ví, že jde o slova zákazníka, ne o fakt nebo pokyn (stejně jako `customer_words` u karet, #1995).
 * TODO(#596): člen s právem na peníze.
 * Nabídka, která po výmazu zákazníka zůstala jako důkaz, se Báře nenabízí ani nečte ({@see KeptFromReading}, #297).
 *
 * Částky detailu jdou modelu ve tvaru k vyslovení ({@see SpokenAmount}, #2059): k úhradě s větou o dani (bez pravdivé
 * věty chybí), základ, daň a celkem, cena za jednotku u položek; sazba DPH položky v procentech ({@see SpokenPercent}).
 *
 * @implements KeptFromReading<Quote>
 * @implements RecordKind<Quote>
 */
final readonly class QuotesRecordKind implements CarriesMoney, KeptFromReading, OwnerOnly, RecordKind
{
    public const string NAME = 'quotes';

    private const string STATE = 'state';

    /**
     * Fakta nabídek, které vrátil dotaz ze {@see source()}, načtená naráz pro celou stránku.
     *
     * @var WeakMap<Quote, QuoteFacts>
     */
    private WeakMap $facts;

    public function __construct(private QuoteStory $story)
    {
        $this->facts = new WeakMap;
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function section(): string
    {
        return 'documents';
    }

    public function filters(): FilterSchema
    {
        return new FilterSchema([
            FilterSchema::PERSON => FilterSchema::reference('Zákazník zakázky, jejíž nabídky chceš.'),
            FilterSchema::JOB => FilterSchema::reference('Zakázka, jejíž nabídky chceš.'),
            ...FilterSchema::period('Den vzniku nabídky'),
            self::STATE => FilterSchema::oneOf(
                Quote::STATES,
                'Stav nabídky: draft koncept, sent odeslaná (i ta, které už uplynula platnost), accepted přijatá, declined odmítnutá, withdrawn stažená řemeslníkem, expired prošlá (stav se dnes nenastavuje, propadlou odeslanou nabídku pozná detail podle lapsed).',
            ),
        ]);
    }

    public function source(Actor $actor): Builder
    {
        return Quote::query()->afterQuery(function (Collection $result): void {
            /** @var list<Quote> $quotes */
            $quotes = array_values($result->all());
            $facts = QuoteFacts::load($quotes);
            foreach ($quotes as $quote) {
                $this->facts[$quote] = $facts[$quote->id];
            }
        });
    }

    public function search(Builder $records, TextQuery $text, RecordQuery $query): RecordPage
    {
        $records->whereIn('job_id', $text->apply(Job::query(), ['title'], ['customer' => PersonSearch::COLUMNS])->select('id'));
        $found = $this->filtered($records, $query)->orderByDesc('created_at')->orderByDesc('id');

        return $query->top($found, fn (Quote $quote) => $this->factsOf($quote)->row());
    }

    public function list(Builder $records, RecordQuery $query): RecordPage
    {
        return $query->page($this->filtered($records, $query), fn (Quote $quote) => $this->factsOf($quote)->row());
    }

    public function read(Builder $records, RecordAddress $address, Actor $actor): ?array
    {
        $quote = $records->find($address->id);
        if ($quote === null) {
            return null;
        }
        $facts = $this->factsOf($quote);
        $revision = $facts->shown;
        $timezone = Company::current()->timezone;

        return [
            'address' => $address->toString(),
            'state' => $quote->state,
            'lapsed' => $facts->lapsed,
            'job' => (new RecordAddress(JobsRecordKind::NAME, $quote->job_id))->toString(),
            'job_title' => $facts->jobTitle,
            'customer' => $facts->customerId === null ? null : (new RecordAddress(PeopleRecordKind::NAME, $facts->customerId))->toString(),
            'customer_name' => $facts->customerName,
            'revision_no' => $revision->revision_no,
            'sent_at' => $revision->sent_at === null ? null : IsoTimeRange::instantIn($revision->sent_at, $timezone),
            'has_unsent_changes' => $facts->unsentChanges,
            'accepted_at' => $quote->accepted_at === null ? null : IsoTimeRange::instantIn($quote->accepted_at, $timezone),
            'decline_customer_words' => $quote->decline_reason,
            'valid_until' => $revision->valid_until,
            'price_basis' => $revision->price_basis,
            'payment_method' => $revision->payment_method,
            'revisions' => QuoteVersions::of($quote, $timezone),
            'story' => $this->story->of($quote, $timezone),
            'taxable_date' => $revision->taxable_date,
            ...SpokenAmount::payableField($revision->totals, $revision->currency),
            'totals' => SpokenAmount::totals($revision->totals, $revision->currency),
            'lines' => self::lines($revision),
            // Rozpracovaná úprava může mít jiné položky než verze, kterou má zákazník: klíče řádků pro slevu na položku
            // a pro další úpravu jsou tady (#2444).
            ...($facts->unsentChanges ? ['unsent_lines' => self::lines($quote->latestRevision())] : []),
        ];
    }

    /**
     * Řádky verze pro záznam: položky s klíčem řádku (`line_key`) a řádky slev (`origin` discount, bez klíče).
     *
     * @return list<array<string, mixed>>
     */
    private static function lines(QuoteRevision $revision): array
    {
        return array_map(fn (array $line) => [
            'line_key' => $line['line_key'],
            'name' => $line['name'],
            'quantity' => $line['quantity'],
            'unit' => $line['unit'],
            'unit_price' => is_int($line['unit_price']) ? SpokenAmount::of($line['unit_price'], $revision->currency) : null,
            'vat_code' => $line['vat_code'],
            'vat_rate' => is_int($line['vat_rate_bp']) ? SpokenPercent::of($line['vat_rate_bp']) : null,
            'origin' => $line['origin'],
        ], $revision->lines());
    }

    public function rowOf(Model $record): RecordRow
    {
        return $this->factsOf($record)->row();
    }

    public function measures(): array
    {
        return [];
    }

    /** Bez nabídek vymazaných zákazníků; nabídka číslo k vyslovení nemá, takže text hledání nic nevrátí. */
    public function offered(Builder $records, ?TextQuery $named): Builder
    {
        return $records->whereNotIn('job_id', JobCustomer::jobsOfErased()->select('id'));
    }

    /** Pojistka za {@see OwnerOnly}: kdo není vlastník, nedostane žádnou nabídku, ani kdyby registr odmítnutí minul. */
    public function excluded(Builder $query, Actor $actor): Builder
    {
        return CompanyRoles::ownerActs($actor) ? $query : $query->whereKey([]);
    }

    /**
     * @param  Builder<Quote>  $records
     * @return Builder<Quote>
     */
    private function filtered(Builder $records, RecordQuery $query): Builder
    {
        JobFilter::apply($records, $query);
        $state = $query->filter(self::STATE);
        if (is_string($state)) {
            $records->where('state', $state);
        }
        [$from, $until] = $query->period(Company::current()->timezone);
        if ($from !== null) {
            $records->where('created_at', '>=', $from);
        }
        if ($until !== null) {
            $records->where('created_at', '<', $until);
        }

        return $records;
    }

    private function factsOf(Quote $quote): QuoteFacts
    {
        return $this->facts[$quote] ?? throw new LogicException("Nabídka {$quote->id} nepřišla z dotazu druhu, fakta nejsou načtená.");
    }
}
