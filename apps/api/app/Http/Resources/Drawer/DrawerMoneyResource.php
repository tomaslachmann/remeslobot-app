<?php

namespace App\Http\Resources\Drawer;

use App\Domain\Documents\Billing\BillingState;
use App\Domain\Drawer\Sections\Money\Money;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Přihrádka Peníze (#293, návrh 10c) tak, jak ji přečetl {@see Money::overview()}: souhrn měsíce, kdo dluží
 * a naposledy zaplaceno.
 *
 * @property array{month: array{month: string, from: string, to: string, currency: string, invoiced: int, paid: int, waiting: int, overdue: int, invoices_count: int, costs: array{spent: int, count: int}}, debtors: list<array{invoice: string, number: string, buyer: string|null, customer: string, payable: int, outstanding: int, due_date: string, billing_state: string, days_overdue: int|null, reminders_sent: int, last_reminder_on: string|null}>, recent_payments: list<array{payment: string, paid_on: string, amount: int, currency: string, source: string, invoices: list<array{invoice: string, number: string, buyer: string|null, customer: string, allocated: int}>}>} $resource
 */
final class DrawerMoneyResource extends JsonResource
{
    public static $wrap = null;

    /** @return array{month: array{month: string, from: string, to: string, currency: string, invoiced: int, paid: int, waiting: int, overdue: int, invoices_count: int, costs: array{spent: int, count: int}}, debtors: list<array{invoice: string, number: string, buyer: string|null, customer: string, payable: int, outstanding: int, due_date: string, billing_state: string, days_overdue: int|null, reminders_sent: int, last_reminder_on: string|null}>, recent_payments: list<array{payment: string, paid_on: string, amount: int, currency: string, source: string, invoices: list<array{invoice: string, number: string, buyer: string|null, customer: string, allocated: int}>}>} */
    public function toArray(Request $request): array
    {
        $money = $this->resource;

        // Tvar pole bere kontrakt z inline `@var`.
        return [
            /** @var array{month: string, from: string, to: string, currency: string, invoiced: int, paid: int, waiting: int, overdue: int, invoices_count: int, costs: array{spent: int, count: int}} */
            'month' => $money['month'],
            /**
             * `billing_state` je `payable` (k úhradě), nebo `overdue` (po splatnosti).
             *
             * @var list<array{invoice: string, number: string, buyer: string|null, customer: string, payable: int, outstanding: int, due_date: string, billing_state: BillingState, days_overdue: int|null, reminders_sent: int, last_reminder_on: string|null}>
             */
            'debtors' => $money['debtors'],
            /**
             * `source` říká, odkud o platbě Bára ví: `manual` (řekl řemeslník), nebo `bank` (z banky).
             *
             * @var list<array{payment: string, paid_on: string, amount: int, currency: string, source: string, invoices: list<array{invoice: string, number: string, buyer: string|null, customer: string, allocated: int}>}>
             */
            'recent_payments' => $money['recent_payments'],
        ];
    }
}
