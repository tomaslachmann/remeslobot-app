<?php

namespace App\Domain\Proposals\Commands\IssueInvoice\Blockers\RequiredDetails;

use App\Domain\Actions\Rejection;
use App\Domain\Documents\Snapshot\RequiredDetails;
use App\Domain\Proposals\Commands\IssueInvoice\Blockers\IssueBlocker;
use App\Domain\Proposals\Commands\IssueInvoice\InvoiceDraftFacts;

/**
 * Chybějící povinné údaje stran (údaje firmy, fakturační údaje odběratele): tatáž kontrola {@see RequiredDetails}
 * jako vystavení, jen karta ukáže všechny chybějící najednou (`data.missing`). Bára se doptá stávajícími nástroji
 * (`propose_billing_details`, `propose_company_details`).
 */
final readonly class RequiredDetailsBlocker implements IssueBlocker
{
    public function reasons(InvoiceDraftFacts $facts): array
    {
        try {
            RequiredDetails::check($facts->supplier, $facts->buyer, $facts->lines);
        } catch (Rejection $rejection) {
            $missing = $rejection->data['missing'] ?? [$rejection->reasonCode];

            return array_values(array_map(fn (string $code) => ['code' => $code, 'reason' => RequiredDetails::REASONS[$code] ?? $rejection->getMessage()], is_array($missing) ? array_filter($missing, 'is_string') : []));
        }

        return [];
    }
}
