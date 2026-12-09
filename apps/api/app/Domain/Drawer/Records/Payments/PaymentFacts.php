<?php

namespace App\Domain\Drawer\Records\Payments;

use App\Domain\Documents\Document;
use App\Domain\Documents\Payment\IssuedPayment;
use App\Domain\Documents\Payment\Payment;
use App\Domain\Jobs\Job;
use LogicException;

/**
 * Doklady, na které platba šla (její alokace), s číslem, odběratelem a zákazníkem zakázky; načtené naráz pro celou
 * stránku plateb. Ruční platba má jednu alokaci, ale tvar počítá s víc doklady (platby z banky, #52).
 */
final readonly class PaymentFacts
{
    /**
     * @param  list<array{id: string, number: string, buyer: string|null, job_id: string|null, customer_id: string|null, amount: int}>  $documents
     */
    public function __construct(public array $documents) {}

    /**
     * Fakta plateb ve firmě z `CompanyContext::run()` (RLS).
     *
     * @param  list<Payment>  $payments
     * @return array<string, self> podle ID platby
     */
    public static function load(array $payments): array
    {
        if ($payments === []) {
            return [];
        }
        $allocations = Payment::allocationsOf(array_map(fn (Payment $payment) => $payment->id, $payments));
        $documents = Document::query()->whereIn('id', $allocations->pluck('document_id')->unique()->values()->all())->get()->keyBy('id');
        // TODO(#1879): zákazník z dokladu (`DocumentCustomer`), aby ho měl i doklad bez zakázky.
        $customers = Job::query()->whereIn('id', $documents->pluck('job_id')->filter()->unique()->values()->all())->pluck('customer_person_id', 'id');

        $byPayment = [];
        foreach ($allocations as $allocation) {
            $document = $documents[$allocation->document_id] ?? throw new LogicException("Platba {$allocation->payment_id} míří na doklad {$allocation->document_id}, který ve firmě není.");
            $buyer = $document->buyer_snapshot['name'] ?? null;
            $byPayment[$allocation->payment_id][] = [
                'id' => $document->id,
                'number' => IssuedPayment::of($document)->documentNumber,
                'buyer' => is_string($buyer) ? $buyer : null,
                'job_id' => $document->job_id,
                'customer_id' => $document->job_id !== null && is_string($customers[$document->job_id] ?? null) ? $customers[$document->job_id] : null,
                'amount' => (int) $allocation->amount,
            ];
        }

        return array_map(fn (array $documents) => new self($documents), $byPayment);
    }
}
