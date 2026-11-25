<?php

namespace App\Domain\Costs\Receipts\Attachment;

use App\Domain\Costs\Actions\AttachCostReceipt;

/** Dvojice částek ukázaná řemeslníkovi a zpráva a tah, ve kterých vznikla. */
final readonly class ReceiptAttachment
{
    public function __construct(
        public string $inputId,
        public string $turnId,
        public int $total,
        public string $currency,
        public int $receiptTotal,
        public string $receiptCurrency,
    ) {}

    /** @return array{string, string, int, string, int, string} */
    public function snapshot(): array
    {
        return [$this->inputId, $this->turnId, $this->total, $this->currency, $this->receiptTotal, $this->receiptCurrency];
    }

    public function action(string $fileId, string $costId, bool $useReceipt): AttachCostReceipt
    {
        return new AttachCostReceipt($costId, $fileId, $this->receiptTotal, $this->receiptCurrency, $this->total, $this->currency, $useReceipt);
    }
}
