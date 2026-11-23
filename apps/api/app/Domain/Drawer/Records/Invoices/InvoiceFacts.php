<?php

namespace App\Domain\Drawer\Records\Invoices;

use App\Domain\Documents\Billing\BillingState;
use App\Domain\Documents\Totals\SpokenAmount;

/** Co Bára o faktuře ví: číslo, částka k úhradě, kolik zbývá a stav úhrady (#52 část B2). */
final readonly class InvoiceFacts
{
    public function __construct(
        public string $number,
        public int $payable,
        public int $outstanding,
        public string $currency,
        public BillingState $state,
    ) {}

    /** „2 375 Kč, zbývá 1 375 Kč, splatnost 2026-12-07“; u uhrazené bez zbytku. */
    public function summary(?string $dueDate): string
    {
        $parts = [SpokenAmount::of($this->payable, $this->currency)];
        if ($this->outstanding > 0) {
            $parts[] = 'zbývá '.SpokenAmount::of($this->outstanding, $this->currency);
        }
        if ($dueDate !== null) {
            $parts[] = 'splatnost '.$dueDate;
        }

        return implode(', ', $parts);
    }
}
