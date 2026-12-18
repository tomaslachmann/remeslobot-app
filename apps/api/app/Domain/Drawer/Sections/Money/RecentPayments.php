<?php

namespace App\Domain\Drawer\Sections\Money;

use App\Domain\Documents\Payment\Payment;
use App\Domain\Drawer\Records\Invoices\InvoicesRecordKind;
use App\Domain\Drawer\Records\Payments\PaymentFacts;
use App\Domain\Drawer\Records\Payments\PaymentsRecordKind;
use App\Domain\Drawer\Records\People\PeopleRecordKind;
use App\Domain\Drawer\Records\RecordAddress;

/**
 * Naposledy zaplaceno (návrh 10c): platné platby firmy od nejnovějšího dne platby, stornované ne
 * ({@see Payment::whereReversed()}), s tím, odkud o ní Bára ví (`source`: `manual` řekl řemeslník, `bank` z banky;
 * vize 5.7). U každé doklady, na které šla, s číslem, odběratelem a zákazníkem
 * ({@see PaymentFacts}). Další platby čte aplikace výpisem druhu `payments`.
 */
final class RecentPayments
{
    /**
     * @return list<array{payment: string, paid_on: string, amount: int, currency: string, source: string, invoices: list<array{invoice: string, number: string, buyer: string|null, customer: string, allocated: int}>}>
     */
    public static function of(int $limit): array
    {
        /** @var list<Payment> $payments */
        $payments = array_values(Payment::whereReversed(Payment::query(), false)->orderByDesc('paid_on')->orderByDesc('id')->limit($limit)->get()->all());
        $facts = PaymentFacts::load($payments);

        return array_map(fn (Payment $payment): array => [
            'payment' => (new RecordAddress(PaymentsRecordKind::NAME, $payment->id))->toString(),
            'paid_on' => $payment->paid_on,
            'amount' => (int) $payment->amount,
            'currency' => $payment->currency,
            'source' => $payment->source,
            'invoices' => array_map(fn (array $document): array => [
                'invoice' => (new RecordAddress(InvoicesRecordKind::NAME, $document['id']))->toString(),
                'number' => $document['number'],
                'buyer' => $document['buyer'],
                'customer' => (new RecordAddress(PeopleRecordKind::NAME, $document['customer_id']))->toString(),
                'allocated' => $document['amount'],
            ], isset($facts[$payment->id]) ? $facts[$payment->id]->documents : []),
        ], $payments);
    }
}
