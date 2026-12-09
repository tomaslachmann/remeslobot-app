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
        $method = data_get($input, 'payment_method');
        $method = is_string($method) ? PaymentMethod::tryFrom($method) : null;
        $days = data_get($input, 'due_days');
        $account = data_get($input, 'bank_account_id');
        if ($method === null || ! is_int($days) || ($account !== null && ! is_string($account))) {
            return null;
        }

        return new self($method, $days, $account);
    }
}
