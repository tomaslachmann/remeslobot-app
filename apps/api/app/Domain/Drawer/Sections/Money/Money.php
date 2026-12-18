<?php

namespace App\Domain\Drawer\Sections\Money;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Company\Company;
use App\Domain\Drawer\Records\Invoices\InvoicesRecordKind;
use App\Domain\Drawer\Records\RecordKinds;

/**
 * Přihrádka Peníze, jak ji čte aplikace (#293, návrh 10c, příběh 136): souhrn měsíce ({@see MonthSummary}), kdo dluží
 * ({@see Debtors}) a naposledy zaplaceno ({@see RecentPayments}). Jen čtení; peníze počítá kód ze stavu úhrady
 * a zapečetěných částek, nic se nezapisuje. Finance vidí ten, kdo smí faktury (zakladatel 9. 11. 2026: „Finance jen
 * majitel“): hranici drží registr druhů, přihrádka si vlastní nedělá. Čte ve firmě z `CompanyContext::run()` volajícího.
 */
final readonly class Money
{
    /** Kolik posledních plateb přihrádka ukáže; další jsou ve výpisu druhu `payments`. */
    public const int RECENT_PAYMENTS = 5;

    public function __construct(private RecordKinds $kinds, private MonthSummary $month, private Debtors $debtors) {}

    /**
     * @return array{month: array{month: string, from: string, to: string, currency: string, invoiced: int, paid: int, waiting: int, overdue: int, invoices_count: int, costs: array{spent: int, count: int}}, debtors: list<array{invoice: string, number: string, buyer: string|null, customer: string, payable: int, outstanding: int, due_date: string, billing_state: string, days_overdue: int|null, reminders_sent: int, last_reminder_on: string|null}>, recent_payments: list<array{payment: string, paid_on: string, amount: int, currency: string, source: string, invoices: list<array{invoice: string, number: string, buyer: string|null, customer: string, allocated: int}>}>}
     *
     * @throws Rejection kdo faktury číst nesmí ({@see RecordKinds::refusal()})
     */
    public function overview(Actor $actor): array
    {
        $refusal = $this->kinds->refusal(InvoicesRecordKind::NAME, $actor);
        if ($refusal !== null) {
            throw $refusal;
        }
        $today = Company::current()->today();

        return [
            'month' => $this->month->of($today, $actor),
            'debtors' => $this->debtors->of(IssuedInvoices::of($today), $today),
            'recent_payments' => RecentPayments::of(self::RECENT_PAYMENTS),
        ];
    }
}
