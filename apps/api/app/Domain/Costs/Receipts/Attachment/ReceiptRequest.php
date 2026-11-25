<?php

namespace App\Domain\Costs\Receipts\Attachment;

/**
 * Záměr z nástroje a zpráva, ve které ho Bára předala. Mezi tahy si nic nepamatuje: každé volání
 * se řídí jen stavem fotky a nákladů v databázi.
 */
final readonly class ReceiptRequest
{
    /** Řemeslník řekl nebo potvrdil, že fotka je doklad k nákladu, který už zapsal větou. */
    public const string ATTACH = 'attach';

    /** Řemeslník řekl, že fotka je jiný, nový nákup. */
    public const string NEW = 'new';

    /** Řemeslník řekl, že fotka k nákladu, u kterého je, nepatří. */
    public const string DETACH = 'detach';

    /** Řemeslník výslovně řekl, že má platit částka z doložené účtenky. */
    public const string RECEIPT_AMOUNT = 'use_receipt_amount';

    public const array MODES = [self::ATTACH, self::NEW, self::RECEIPT_AMOUNT, self::DETACH];

    public function __construct(
        public string $inputId,
        public ?string $previousInputId = null,
        public ?string $costId = null,
        public ?string $mode = null,
    ) {}

    /** Bára předala, že řemeslník fotkou dokládá náklad, který už zapsal. */
    public function attaches(): bool
    {
        return $this->mode === self::ATTACH;
    }
}
