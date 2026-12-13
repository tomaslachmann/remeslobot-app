<?php

namespace App\Domain\Assistant\Tools\InvoiceCard;

use App\Domain\Documents\Issuance\PaymentTerms;
use App\Domain\Documents\Totals\PaymentMethod;
use App\Domain\Proposals\Commands\IssueInvoice\InvoiceCardInput;

/**
 * Platební podmínky, se kterými karta faktury vznikne ({@see InvoiceCards::raise()}, #1513): způsob platby, lhůta
 * splatnosti ve dnech od vystavení a účet firmy (`null` = výchozí účet). Bez nich výchozí podmínky z jediné definice
 * ({@see PaymentTerms::DEFAULT_METHOD}, {@see PaymentTerms::DEFAULT_DUE_DAYS}). Meze a účet ověří {@see PaymentTerms} při skládání karty; tady se jen nesou.
 */
final readonly class InvoiceTerms
{
    public function __construct(
        public PaymentMethod $method = PaymentTerms::DEFAULT_METHOD,
        public int $dueDays = PaymentTerms::DEFAULT_DUE_DAYS,
        public ?string $bankAccountId = null,
    ) {}

    /** Podmínky ze vstupu uložené karty ({@see InvoiceCardInput}); `null`, když je vstup nenese. */
    public static function ofCard(mixed $input): ?self
    {
        $terms = InvoiceCardInput::termsOf($input);

        return $terms === null ? null : new self(...$terms);
    }
}
