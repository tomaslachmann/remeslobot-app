<?php

namespace App\Domain\Proposals\Commands\IssueInvoice\Blockers\BankAccount;

use App\Domain\Documents\Issuance\PaymentTerms;
use App\Domain\Proposals\Commands\IssueInvoice\Blockers\IssueBlocker;
use App\Domain\Proposals\Commands\IssueInvoice\InvoiceDraftFacts;

/**
 * Bezhotovostní platba bez bankovního účtu firmy: platební podmínky nejdou sestavit ({@see PaymentTerms}) a vystavení
 * skončí `bank_account_required`. Karta pak nemá otisk náhledu.
 */
final readonly class BankAccountBlocker implements IssueBlocker
{
    public function reasons(InvoiceDraftFacts $facts): array
    {
        $rejection = $facts->paymentRejection;

        return $rejection === null ? [] : [['code' => $rejection->reasonCode, 'reason' => $rejection->getMessage()]];
    }
}
