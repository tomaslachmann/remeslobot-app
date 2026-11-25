<?php

namespace App\Domain\Costs\Receipts\Attachment;

/** Záměr z nástroje a identita zprávy a tahu, ve kterém ho Bára předala. */
final readonly class ReceiptRequest
{
    public const string FIND = 'find';

    public const string NEW = 'new';

    public const string ATTACH = 'attach';

    public const string RECEIPT = 'receipt';

    public const array MODES = [self::FIND, self::ATTACH, self::NEW];

    public const array AMOUNT_CHOICES = [self::RECEIPT];

    public function __construct(
        public string $inputId,
        public string $turnId,
        public ?string $previousInputId = null,
        public ?string $costId = null,
        public ?string $mode = null,
        public ?string $amountChoice = null,
        public ?int $candidateNumber = null,
    ) {}

    public function attaches(): bool
    {
        return $this->costId !== null || $this->amountChoice !== null || $this->candidateNumber !== null;
    }

    public function follows(string $inputId, string $turnId): bool
    {
        return $this->inputId !== $inputId && $this->turnId !== $turnId;
    }
}
