<?php

namespace App\Domain\Drawer\Sections\Money;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Documents\Billing\BillingState;
use App\Domain\Documents\Billing\DocumentBilling;
use App\Domain\Documents\Document;
use App\Domain\Documents\Payment\IssuedPayment;
use App\Domain\Documents\Totals\ExactAmount;
use App\Domain\Drawer\Records\Costs\CostsRecordKind;
use App\Domain\Drawer\Records\FilterSchema;
use App\Domain\Drawer\Records\RecordKinds;
use App\Support\Time\LocalDate;

/**
 * Souhrn měsíce přihrádky Peníze (návrh 10c): faktury vystavené v kalendářním měsíci dne `$today` firmy.
 * `invoiced` je součet jejich částek k úhradě ({@see IssuedPayment}), `paid` součet platných alokací plateb na ně
 * ({@see DocumentBilling::allocated()}, bez stornovaných), `waiting` zbytek těch k úhradě a `overdue` zbytek těch po
 * splatnosti ({@see DocumentBilling::balances()}). Co dobropis ubral, v žádném z posledních tří není. `costs` jsou
 * náklady s nákupem v tomtéž měsíci, sečtené mírou `spent` druhu `costs` (#1543): jen CZK, bez nákladů s nejasnou
 * částkou, s počtem sečtených. Částky v haléřích; doklady i platby jsou jen v CZK (CHECK tabulek).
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
        $ids = array_map(fn (Document $document) => $document->id, $invoices->documents);
        $costs = $this->kinds->total(CostsRecordKind::NAME, CostsRecordKind::SPENT, [FilterSchema::FROM => (string) $from, FilterSchema::TO => (string) $to], $actor);

        return [
            'month' => sprintf('%04d-%02d', $from->year, $from->month),
            'from' => (string) $from,
            'to' => (string) $to,
            'currency' => self::CURRENCY,
            'invoiced' => ExactAmount::sum(array_map(fn (Document $document) => IssuedPayment::of($document)->payable, $invoices->documents)),
            'paid' => ExactAmount::sum(array_values(DocumentBilling::allocated($ids))),
            'waiting' => self::outstanding($invoices, BillingState::Payable),
            'overdue' => self::outstanding($invoices, BillingState::Overdue),
            'invoices_count' => count($invoices->documents),
            'costs' => ['spent' => $costs->value, 'count' => $costs->count],
        ];
    }

    /** @throws Rejection když se součet nevejde do `bigint` ({@see ExactAmount::sum()}) */
    private static function outstanding(IssuedInvoices $invoices, BillingState $state): int
    {
        return ExactAmount::sum(array_map(fn (Document $document) => $invoices->outstanding($document), $invoices->in($state)));
    }
}
