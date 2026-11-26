<?php

namespace App\Domain\Proposals\Commands\IssueInvoice;

use App\Domain\Actions\Rejection;
use App\Domain\Documents\Document;
use App\Domain\Documents\Issuance\DocumentContent;
use App\Domain\Documents\Issuance\PaymentTerms;
use App\Domain\Documents\Snapshot\Parties;
use App\Support\Time\LocalDate;

/**
 * Co o konceptu faktury ví karta vystavení v okamžiku vzniku (#1160): položky ve tvaru dokladu, strany, jak by je
 * vystavení zapečetilo, a platební podmínky, nebo proč je sestavit nešlo. Čtou z toho důvody, které brání vystavení
 * ({@see Blockers\IssueBlocker}).
 *
 * @phpstan-import-type ContentLine from DocumentContent
 */
final readonly class InvoiceDraftFacts
{
    /**
     * @param  non-empty-list<ContentLine>  $lines
     * @param  array{name: string, ico: string|null, dic: string|null, vat_payer: bool, address: array<string, string|null>, registry_entry: string|null, bank_account: array{number: string, iban: string}|null}  $supplier  {@see Parties::supplier()}
     * @param  array{person_id: string, name: string|null, ico: string|null, dic: string|null, address: array<string, string|null>}  $buyer  {@see Parties::buyer()}
     * @param  Rejection|null  $paymentRejection  proč podmínky platby nejdou sestavit (`bank_account_required`)
     */
    public function __construct(
        public Document $draft,
        public LocalDate $day,
        public array $lines,
        public array $supplier,
        public array $buyer,
        public ?PaymentTerms $terms,
        public ?Rejection $paymentRejection,
    ) {}
}
