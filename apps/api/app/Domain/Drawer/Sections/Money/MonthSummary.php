<?php

namespace App\Domain\Drawer\Sections\Money;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Documents\Billing\BillingState;
use App\Domain\Documents\Billing\DocumentBilling;
use App\Domain\Documents\Document;
use App\Domain\Documents\Payment\IssuedPayment;
use App\Domain\Documents\Payment\Payment;
use App\Domain\Documents\Totals\ExactAmount;
use App\Domain\Drawer\Records\Costs\CostsRecordKind;
use App\Domain\Drawer\Records\FilterSchema;
use App\Domain\Drawer\Records\RecordKinds;
use App\Support\Time\LocalDate;

/**
 * Souhrn měsíce přihrádky Peníze (návrh 10c) za kalendářní měsíc dne `$today` firmy. `invoiced`, `waiting`
 * a `overdue` jsou po fakturách vystavených v tom měsíci: `invoiced` součet jejich částek k úhradě
 * ({@see IssuedPayment}), `waiting` zbytek těch k úhradě a `overdue` zbytek těch po splatnosti
 * ({@see DocumentBilling::balances()}). `paid` jsou peníze, které v tom měsíci přišly (zakladatel 18. 12. 2026: „Podle
 * data platby“): platné platby s dnem platby v měsíci, stornované ne ({@see Payment::whereReversed()}), ať šly na
 * fakturu z kteréhokoli měsíce. Den platby je den v čase firmy. `costs` jsou náklady s nákupem v tomtéž měsíci,
 * sečtené mírou `spent` druhu `costs` (#1543): jen CZK, bez nákladů s nejasnou částkou, s počtem sečtených. Částky
 * v haléřích s DPH (zakladatel 18. 12. 2026: „S DPH“); doklady i platby jsou jen v CZK (CHECK tabulek).
 */
final readonly class MonthSummary
{
    public const string CURRENCY = 'CZK';

    public function __construct(private RecordKinds $kinds) {}

    /**
     * @return array{month: string, from: string, to: string, currency: string, invoiced: int, paid: int, waiting: int, overdue: int, invoices_count: int, costs: array{spent: int, count: int}}
     *
     * @throws Rejection náklady čte jen ten, kdo smí součty ({@see RecordKinds::total()})
     */
    public function of(LocalDate $today, Actor $actor): array
    {
        $from = $today->firstOfMonth();
        // Od prvního dne je měsíc nejvýš 31 dní, takže den o 31 dál leží vždy v příštím měsíci.
        $to = $from->plusDays(31)->firstOfMonth()->previous();
        $invoices = IssuedInvoices::of($today, $from, $to);
        $costs = $this->kinds->total(CostsRecordKind::NAME, CostsRecordKind::SPENT, [FilterSchema::FROM => (string) $from, FilterSchema::TO => (string) $to], $actor);

        return [
            'month' => sprintf('%04d-%02d', $from->year, $from->month),
            'from' => (string) $from,
            'to' => (string) $to,
            'currency' => self::CURRENCY,
            'invoiced' => ExactAmount::sum(array_map(fn (IssuedPayment $payment) => $payment->payable, array_values(IssuedPayment::ofAll($invoices->documents)))),
            'paid' => self::received($from, $to),
            'waiting' => self::outstanding($invoices, BillingState::Payable),
            'overdue' => self::outstanding($invoices, BillingState::Overdue),
            'invoices_count' => count($invoices->documents),
            'costs' => ['spent' => $costs->value, 'count' => $costs->count],
        ];
    }

    /**
     * Peníze přijaté ve dnech `$from` až `$to` včetně: částky platných plateb podle dne platby.
     *
     * @throws Rejection když se součet nevejde do `bigint` ({@see ExactAmount::sum()})
     */
    private static function received(LocalDate $from, LocalDate $to): int
    {
        /** @var list<int> $amounts */
        $amounts = Payment::whereReversed(Payment::query(), false)->whereBetween('paid_on', [(string) $from, (string) $to])->pluck('amount')->all();

        return ExactAmount::sum($amounts);
    }

    /** @throws Rejection když se součet nevejde do `bigint` ({@see ExactAmount::sum()}) */
    private static function outstanding(IssuedInvoices $invoices, BillingState $state): int
    {
        return ExactAmount::sum(array_map(fn (Document $document) => $invoices->outstanding($document), $invoices->in($state)));
    }
}
