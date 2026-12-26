<?php

namespace App\Domain\Drawer\Records\Costs;

use App\Domain\Actions\Actor;
use App\Domain\Company\Company;
use App\Domain\Company\CompanyRoles;
use App\Domain\Costs\Cost;
use App\Domain\Costs\CostTotals;
use App\Domain\Costs\Receipts\Lines\ReceiptItems;
use App\Domain\Costs\Text\CostText;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\Drawer\Records\AppOnly;
use App\Domain\Drawer\Records\FilterSchema;
use App\Domain\Drawer\Records\Jobs\JobsRecordKind;
use App\Domain\Drawer\Records\Measure;
use App\Domain\Drawer\Records\OwnerOnly;
use App\Domain\Drawer\Records\RecordAddress;
use App\Domain\Drawer\Records\RecordKind;
use App\Domain\Drawer\Records\RecordPage;
use App\Domain\Drawer\Records\RecordQuery;
use App\Domain\Drawer\Records\RecordRow;
use App\Domain\Drawer\Records\TextQuery;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Druh záznamu `costs` (#1543, story #65 UC-6): náklady firmy, aby Bára řekla, kolik řemeslník utratil, které
 * náklady nemají doklad a co je k upřesnění, a na náklad navázala jeho `cost_id`. Čtení nese položky účtenky a kde
 * je náklad přeúčtovaný ({@see ReceiptItems}, #1465). Hledá se v popisu, dodavateli
 * a názvu zakázky; filtruje se zakázkou, obdobím nákupu, stavem, režií a měnou.
 *
 * Stav (`cost_state`, stálá hodnota řádku i filtru; slovo k ní má aplikace) je odvozený, nikdy uložený: k upřesnění
 * je náklad s nejasným údajem, bez dokladu náklad bez fotky účtenky (řekl-li řemeslník „doklad nemám“, nese i `no_receipt`, #1550), jinak je hotový. Stavy se nepřekrývají: nejasný
 * údaj má jen účtenka z fotky (náklad z věty ho odmítne `CostOrigin::admitSpoken()`) a účtenka z fotky doklad má
 * (CHECK `costs_receipt_has_file_check`). Zrušený náklad (#1544) zdroj vyřadí, takže
 * zmizí z výpisu, hledání, čtení i součtů naráz.
 *
 * Kolik je utraceno, sečte kód mírou `spent` přes sdílený {@see CostTotals}: vždy jedna měna (z filtru, jinak
 * CZK), cizí měny se do CZK nesčítají a náklad s nejasnou částkou do součtu nevstoupí; obojí součet řekne
 * v poznámkách. U plátce DPH (stav firmy v okamžiku dotazu) poznámka řekne, že částka je včetně DPH (#1687).
 * Daň ani odpočet nepočítá. Částky jdou modelu jen ve tvaru k vyslovení ({@see SpokenAmount}, #2080); řádek nese
 * nejmenší jednotku měny jen aplikaci.
 *
 * Náklady vidí jen vlastník (zakladatel 23. 11. 2026, #505: „Jen vlastník“): členovi i Hlídači registr čtení
 * odmítne s důvodem ({@see OwnerOnly}); `excluded()` je pojistka. Zákaznický režim čtecí nástroje šuplíku nemá.
 *
 * @implements RecordKind<Cost>
 */
final readonly class CostsRecordKind implements OwnerOnly, RecordKind
{
    public const string NAME = 'costs';

    public const string SPENT = 'spent';

    private const string STATE = 'cost_state';

    private const string NEEDS_CLARIFICATION = 'needs_clarification';

    private const string MISSING_RECEIPT = 'missing_receipt';

    private const string COMPLETE = 'complete';

    private const string ALLOCATION = 'allocation';

    private const string ON_JOB = 'job';

    private const string OVERHEAD = 'overhead';

    private const string CURRENCY = 'currency';

    public function name(): string
    {
        return self::NAME;
    }

    public function section(): string
    {
        return 'money';
    }

    public function filters(): FilterSchema
    {
        return new FilterSchema([
            FilterSchema::JOB => FilterSchema::reference('Zakázka, jejíž náklady chceš.'),
            ...FilterSchema::period('Datum nákupu nákladu'),
            self::STATE => FilterSchema::oneOf([self::NEEDS_CLARIFICATION, self::MISSING_RECEIPT, self::COMPLETE], 'Stav nákladu: needs_clarification k upřesnění (nejasný údaj, třeba částka), missing_receipt bez dokladu, complete s dokladem a jistými údaji.'),
            self::ALLOCATION => FilterSchema::oneOf([self::ON_JOB, self::OVERHEAD], 'Náklady u zakázek (job), nebo režie bez zakázky (overhead).'),
            self::CURRENCY => ['type' => 'string', 'pattern' => '^[A-Z]{3}$', 'description' => 'Měna nákladů (ISO 4217, třeba EUR); součet bez ní sčítá CZK.'],
        ]);
    }

    public function source(Actor $actor): Builder
    {
        return Cost::query()->whereNull('cancelled_at')->with('job:id,title');
    }

    public function search(Builder $records, TextQuery $text, RecordQuery $query): RecordPage
    {
        $found = $this->filtered($text->apply($records, ['description', 'supplier'], ['job' => ['title']]), $query)
            ->orderByDesc('purchased_on')->orderByDesc('id');

        return $query->top($found, fn (Cost $cost) => $this->row($cost));
    }

    public function list(Builder $records, RecordQuery $query): RecordPage
    {
        return $query->page($this->filtered($records, $query), fn (Cost $cost) => $this->row($cost), 'purchased_on');
    }

    public function read(Builder $records, RecordAddress $address, Actor $actor): ?array
    {
        $cost = $records->find($address->id);
        if (! $cost instanceof Cost) {
            return null;
        }

        return [
            'address' => $address->toString(),
            'cost_id' => $cost->id,
            'description' => $cost->description,
            'supplier' => $cost->supplier,
            'purchased_on' => $cost->purchased_on,
            'total' => SpokenAmount::inCurrency($cost->total, $cost->currency),
            'currency' => $cost->currency,
            'vat_amount' => SpokenAmount::inCurrency($cost->vat_amount, $cost->currency),
            'origin' => $cost->origin->value,
            'receipt' => $cost->file_id !== null,
            ...($cost->receiptUnavailable() ? ['no_receipt' => true] : []),
            'cost_state' => self::stateOf($cost),
            'unclear' => $cost->unclear_fields,
            'job' => self::jobAddress($cost),
            ...ReceiptItems::of($cost),
        ];
    }

    public function rowOf(Model $record): RecordRow
    {
        return $this->row($record);
    }

    public function measures(): array
    {
        return [new Measure(
            self::SPENT,
            'Kolik firma utratila za náklady (u zakázek i v režii), v jedné měně; bez filtru currency v CZK.',
            fn (Builder $records, RecordQuery $query) => $this->totals($records, $query)->amountsIn(self::currencyOf($query)),
            currencyOf: self::currencyOf(...),
            notes: fn (Builder $records, RecordQuery $query) => $this->notes($records, $query),
        )];
    }

    /** Pojistka za {@see OwnerOnly}: kdo není vlastník, nedostane žádný náklad, ani kdyby registr odmítnutí minul. */
    public function excluded(Builder $query, Actor $actor): Builder
    {
        return CompanyRoles::ownerActs($actor) ? $query : $query->whereKey([]);
    }

    private static function currencyOf(RecordQuery $query): string
    {
        $currency = $query->filter(self::CURRENCY);

        return is_string($currency) ? $currency : Measure::CZK;
    }

    /**
     * Náklady dotazu po měnách: filtr měny se tu nepoužije, aby šlo říct, co v jiných měnách zůstalo mimo součet.
     *
     * @param  Builder<Model>  $records
     */
    private function totals(Builder $records, RecordQuery $query): CostTotals
    {
        /** @var Builder<Cost> $records */
        // Zakázku nákladu součet nepotřebuje: bez dotazu navíc na `jobs`.
        return CostTotals::of($this->filtered($records->without('job'), $query, currency: false));
    }

    /**
     * Co do součtu nevstoupilo: náklady v jiných měnách, s nejasnou částkou a v období bez jistého data nákupu; u plátce DPH nakonec,
     * že částka je včetně DPH.
     *
     * @param  Builder<Model>  $records
     * @return list<string>
     */
    private function notes(Builder $records, RecordQuery $query): array
    {
        $currency = self::currencyOf($query);
        $totals = $this->totals($records->clone(), $query);
        /** @var Builder<Cost> $records */
        $notes = [];
        foreach (array_diff($totals->currencies(), [$currency]) as $other) {
            $notes[] = "Náklady v {$other} v součtu nejsou, měny se nesčítají (počet: {$totals->count($other)}). Sečti je zvlášť s filtrem currency {$other}.";
        }
        if (($unclear = $totals->unclear($currency)) > 0) {
            $notes[] = "Náklady s nejasnou částkou v součtu nejsou (počet: {$unclear}). Ve výpisu mají stav needs_clarification; řekni, že součet je bez nich.";
        }
        if (($unknown = $totals->unknownCurrency()) > 0) {
            $notes[] = "Náklady s nejasnou měnou nejsou v žádném součtu ani ve výpisu s filtrem currency (počet: {$unknown}). Vypíšeš je se stavem needs_clarification bez filtru měny; řekni, že součet je bez nich.";
        }
        $hasPeriod = $query->filter(FilterSchema::FROM) !== null || $query->filter(FilterSchema::TO) !== null;
        $undated = $hasPeriod ? $this->filtered($records, $query, period: false)->whereNull('purchased_on')->count() : 0;
        if ($undated > 0) {
            $notes[] = "Náklady bez jistého data nákupu do období nespadly a v součtu nejsou (počet: {$undated}).";
        }

        if (Company::current()->vat_payer) {
            $notes[] = 'Firma je plátce DPH: částky nákladů jsou tak, jak jsou na dokladech, tedy včetně DPH. Řekni, že součet je včetně DPH.';
        }

        return $notes;
    }

    /**
     * @param  Builder<Cost>  $records
     * @return Builder<Cost>
     */
    private function filtered(Builder $records, RecordQuery $query, bool $period = true, bool $currency = true): Builder
    {
        $job = $query->filter(FilterSchema::JOB);
        if (is_string($job)) {
            $records->where('job_id', $job);
        }
        $allocation = $query->filter(self::ALLOCATION);
        if ($allocation === self::OVERHEAD) {
            $records->whereNull('job_id');
        } elseif ($allocation === self::ON_JOB) {
            $records->whereNotNull('job_id');
        }
        $state = $query->filter(self::STATE);
        if ($state === self::NEEDS_CLARIFICATION) {
            $records->where('needs_clarification', true);
        } elseif ($state === self::MISSING_RECEIPT) {
            $records->where('needs_clarification', false)->whereNull('file_id');
        } elseif ($state === self::COMPLETE) {
            $records->where('needs_clarification', false)->whereNotNull('file_id');
        }
        $currencyCode = $query->filter(self::CURRENCY);
        if ($currency && is_string($currencyCode)) {
            $records->where('currency', $currencyCode);
        }
        if ($period) {
            $timezone = Company::current()->timezone->name;
            [$from, $until] = $query->period(Company::current()->timezone);
            // Datum nákupu je den bez času: meze dotazu jsou dny v pásmu firmy, `$until` je už začátek dne po konci.
            if ($from !== null) {
                $records->where('purchased_on', '>=', $from->setTimezone($timezone)->toDateString());
            }
            if ($until !== null) {
                $records->where('purchased_on', '<', $until->setTimezone($timezone)->toDateString());
            }
        }

        return $records;
    }

    /** „Cesta k Novákovi“, pod ním zakázka nebo režie, částka a doklad („Koupelna u Nováka, 2 000 Kč, bez dokladu“). */
    private function row(Cost $cost): RecordRow
    {
        $amount = CostText::amount($cost->total, $cost->currency) ?? 'částka k upřesnění';
        $subtitle = [CostText::allocation($cost), $amount, ...($cost->file_id === null ? ['bez dokladu'] : [])];

        return new RecordRow(
            new RecordAddress(self::NAME, $cost->id),
            $cost->description ?? $cost->supplier ?? 'Náklad',
            implode(', ', $subtitle),
            $cost->purchased_on === null ? null : CarbonImmutable::parse($cost->purchased_on, Company::current()->timezone->name),
            self::stateOf($cost),
            cost: [
                'cost_id' => $cost->id,
                'total' => new AppOnly($cost->total),
                'work_balance' => new AppOnly($cost->workBalanceAmount(Company::current()->vat_payer)),
                'currency' => $cost->currency,
                'receipt' => $cost->file_id !== null,
                // Soubor účtenky potřebuje jen aplikace k náhledu (#1548), model ho v řádku nedostává.
                'receipt_file_id' => new AppOnly($cost->file_id),
                ...($cost->receiptUnavailable() ? ['no_receipt' => true] : []),
                'unclear' => $cost->unclear_fields,
                'job' => self::jobAddress($cost),
            ],
        );
    }

    /** Stav nákladu stejně, jak ho zúží filtr `cost_state` ve {@see filtered()}. */
    private static function stateOf(Cost $cost): string
    {
        if ($cost->needs_clarification) {
            return self::NEEDS_CLARIFICATION;
        }

        return $cost->file_id === null ? self::MISSING_RECEIPT : self::COMPLETE;
    }

    private static function jobAddress(Cost $cost): ?string
    {
        return $cost->job_id === null ? null : (new RecordAddress(JobsRecordKind::NAME, $cost->job_id))->toString();
    }
}
