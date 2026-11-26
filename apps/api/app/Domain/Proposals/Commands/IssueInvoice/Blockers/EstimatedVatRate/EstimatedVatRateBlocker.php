<?php

namespace App\Domain\Proposals\Commands\IssueInvoice\Blockers\EstimatedVatRate;

use App\Domain\Actions\Rejection;
use App\Domain\Documents\Issuance\DocumentContent;
use App\Domain\Documents\Issuance\PaymentTerms;
use App\Domain\Documents\Totals\PaymentMethod;
use App\Domain\Proposals\Commands\IssueInvoice\Blockers\IssueBlocker;
use App\Domain\Proposals\Commands\IssueInvoice\InvoiceDraftFacts;

/**
 * Řádek s odhadnutou sazbou DPH (#1485): vystavení ho odmítne `document_incomplete`. Kontrolu dělá týž
 * {@see DocumentContent::fromDraft()} jako vystavení; způsob platby na ní nezávisí, proto bez podmínek karty
 * stačí hotovost.
 */
final readonly class EstimatedVatRateBlocker implements IssueBlocker
{
    public function reasons(InvoiceDraftFacts $facts): array
    {
        try {
            DocumentContent::fromDraft($facts->draft, $facts->day, $facts->terms ?? new PaymentTerms(PaymentMethod::Cash));
        } catch (Rejection $rejection) {
            if ($rejection->reasonCode === 'document_incomplete') {
                return [['code' => $rejection->reasonCode, 'reason' => $rejection->getMessage()]];
            }
        }

        return [];
    }
}
