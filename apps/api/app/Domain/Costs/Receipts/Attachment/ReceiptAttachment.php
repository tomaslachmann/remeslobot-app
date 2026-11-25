<?php

namespace App\Domain\Costs\Receipts\Attachment;

use App\Domain\Costs\Actions\AttachCostReceipt;

/** Zapsaná částka a částka z doložené fotky. */
final readonly class ReceiptAttachment
{
    public function __construct(
        public int $total,
        public string $currency,
        public int $receiptTotal,
        public string $receiptCurrency,
    ) {}

    public function differs(): bool
    {
        return $this->total !== $this->receiptTotal || $this->currency !== $this->receiptCurrency;
    }

    public function action(string $fileId, string $costId): AttachCostReceipt
    {
        return new AttachCostReceipt($costId, $fileId, $this->receiptTotal, $this->receiptCurrency, $this->total, $this->currency);
    }
}
