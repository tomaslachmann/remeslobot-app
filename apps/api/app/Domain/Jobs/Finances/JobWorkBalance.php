<?php

namespace App\Domain\Jobs\Finances;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Company\Company;
use App\Domain\Company\CompanyRoles;
use App\Domain\Costs\Cost;
use App\Domain\Costs\CostTotals;
use App\Domain\Documents\Billing\JobInvoicedTotals;
use App\Domain\Documents\Totals\ExactAmount;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\Drawer\Records\Measure;
use LogicException;

/**
 * „Kolik zbývá na práci“ u zakázky (#1467, story #65 UC-7; zakladatel 23. 11. 2026 v #505: vyfakturováno minus
 * náklady): jediné místo, které to počítá; čte ho nástroj `job_work_balance` a detail zakázky (#1547). Peníze jen
 * skládá z modulů, které je už počítají: vyfakturované ze zapečetěných dokladů ({@see JobInvoicedTotals}), náklady
 * z {@see CostTotals}. Nic nepočítá znovu a nepřevádí měny.
 *
 * Základ (zakladatel 24. 11. 2026 v #1467: „Plátce bez DPH, neplátce celkem“): u plátce DPH základy bez DPH, u neplátce
 * celkové částky; stav firmy v okamžiku dotazu. Do rozdílu jdou jen CZK (doklady jiné měny nemají); náklady v jiných
 * měnách jsou zvlášť. Co do rozdílu nevstoupilo nebo je z jiného základu, říká {@see $gaps} (výsledek je pak neúplný).
 * Nic nevyfakturováno: rozdíl je záporné náklady. Přehled je pro řemeslníka, ne pro daně; daně řeší účetní.
 *
 * Náklady vidí jen vlastník (zakladatel 23. 11. 2026, #505): kdo vlastník není, dostane `LogicException`; volající
 * ho má zastavit dřív. Volá se v kontextu firmy.
 */
final readonly class JobWorkBalance
{
    public const string WITHOUT_VAT = 'without_vat';

    public const string WITH_VAT = 'with_vat';

    /** Částky nákladů s nejasnou částkou nebo měnou v součtu nejsou. */
    public const string UNCLEAR_COSTS = 'unclear_costs';

    /** Plátce: účtenka bez zapsaného DPH vstoupila celou částkou, základ bez DPH u ní není. */
    public const string COSTS_WITHOUT_VAT_BASE = 'costs_without_vat_base';

    /**
     * @param  string  $basis  {@see WITHOUT_VAT} nebo {@see WITH_VAT}
     * @param  int  $invoiced  vyfakturováno v CZK v haléřích (doklady a dobropisy)
     * @param  int  $documents  kolik vystavených dokladů zakázky se sečetlo
     * @param  int  $costs  náklady zakázky v CZK v haléřích
     * @param  array<string, int>  $gaps  co je neúplné ({@see UNCLEAR_COSTS}, {@see COSTS_WITHOUT_VAT_BASE}) => kolik nákladů
     * @param  array<string, array{sum: int, count: int}>  $otherCurrencies  měna => součet a počet nákladů s jistou částkou, které nejsou v CZK (nejasné jsou v {@see UNCLEAR_COSTS})
     */
    private function __construct(
        public string $basis,
        public int $invoiced,
        public int $documents,
        public int $costs,
        public array $gaps,
        public array $otherCurrencies,
    ) {}

    /**
     * @throws Rejection když se částka nevejde do `bigint`
     * @throws LogicException když `$actor` není vlastník firmy
     */
    public static function of(Actor $actor, string $jobId): self
    {
        if (! CompanyRoles::ownerActs($actor)) {
            throw new LogicException('Náklady zakázky čte jen vlastník firmy.');
        }
        $payer = Company::current()->vat_payer;
        $invoiced = JobInvoicedTotals::of($jobId, $payer);
        $jobCosts = Cost::query()->where('job_id', $jobId)->whereNull('cancelled_at');
        $costs = $payer ? CostTotals::ofBase($jobCosts) : CostTotals::of($jobCosts);
        $other = [];
        $unclear = $costs->unknownCurrency();
        foreach ($costs->currencies() as $currency) {
            $unclear += $costs->unclear($currency);
            if ($currency !== Measure::CZK && $costs->amountsIn($currency) !== []) {
                $other[$currency] = ['sum' => $costs->sum($currency), 'count' => count($costs->amountsIn($currency))];
            }
        }
        $gaps = array_filter([
            self::UNCLEAR_COSTS => $unclear,
            self::COSTS_WITHOUT_VAT_BASE => $costs->withoutBase(Measure::CZK),
        ]);

        return new self($payer ? self::WITHOUT_VAT : self::WITH_VAT, $invoiced['amount'], $invoiced['documents'], $costs->sum(Measure::CZK), $gaps, $other);
    }

    /**
     * Kolik zbývá na práci v haléřích; záporné, když náklady převyšují vyfakturované.
     *
     * @throws Rejection
     */
    public function remaining(): int
    {
        return ExactAmount::subtract($this->invoiced, $this->costs);
    }

    /** Zatím nic nevystaveno: rozdíl je jen záporné náklady. */
    public function nothingInvoiced(): bool
    {
        return $this->documents === 0;
    }

    /** Vyšel rozdíl ze všech podkladů? */
    public function complete(): bool
    {
        return $this->gaps === [];
    }

    /**
     * Pro model jen ve tvaru k vyslovení ({@see SpokenAmount}), holé haléře ne (#2059).
     *
     * @return array{basis: string, invoiced: string, costs: string, remaining: string, nothing_invoiced: bool, complete: bool, gaps: array<string, int>, other_currencies: list<array{currency: string, costs: string, count: int}>}
     *
     * @throws Rejection
     */
    public function spoken(): array
    {
        return [
            'basis' => $this->basis,
            'invoiced' => SpokenAmount::of($this->invoiced),
            'costs' => SpokenAmount::of($this->costs),
            'remaining' => SpokenAmount::of($this->remaining()),
            'nothing_invoiced' => $this->nothingInvoiced(),
            'complete' => $this->complete(),
            'gaps' => $this->gaps,
            'other_currencies' => array_map(fn (string $currency, array $other): array => ['currency' => $currency, 'costs' => SpokenAmount::of($other['sum'], $currency), 'count' => $other['count']], array_keys($this->otherCurrencies), $this->otherCurrencies),
        ];
    }
}
