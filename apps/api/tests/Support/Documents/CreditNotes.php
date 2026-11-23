<?php

namespace Tests\Support\Documents;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Actions\SignatureVerifier;
use App\Domain\Company\Company;
use App\Domain\Documents\Actions\IssueCreditNote;
use App\Domain\Documents\Types\CreditNote\CreditNoteType;
use Tests\Support\Proposals;
use Tests\Support\Proposals\AcceptSignatures;

/**
 * Harness dobropisu (#54): faktura vystavená skutečným `Issuance` z golden vstupu ({@see GoldenDocuments}),
 * koncept dobropisu k ní a akce `IssueCreditNote` řemeslníka s testovacím podpisem.
 */
final class CreditNotes
{
    /** Důvod opravy dobropisů v testech (§ 45 ZDPH); kód ho nevykládá. */
    public const string REASON = 'Účtováno o hodinu víc.';

    /** Faktura z tabulky testů #54: neplátce, pokládka paušálem 9 930 Kč a 8 h práce po 650 Kč, převodem; 15 130 Kč. */
    public const array INVOICE = [
        'price_basis' => 'net',
        'taxable_date' => '2026-11-05',
        'issue_date' => '2026-11-05',
        'payment_method' => 'cashless',
        'rates' => [],
        'lines' => [
            ['description' => 'Pokládka podlahy', 'quantity' => '1.000', 'unit' => 'lump_sum', 'unit_price' => 993000, 'vat_mode' => 'non_payer', 'vat_code' => null],
            ['description' => 'Práce', 'quantity' => '8.000', 'unit' => 'hour', 'unit_price' => 65000, 'vat_mode' => 'non_payer', 'vat_code' => null],
        ],
    ];

    /**
     * Vystavená faktura s obsahem `$input` (tvar golden fixture součtů) u nové zakázky; vrátí její ID.
     *
     * @param  array<string, mixed>  $input
     */
    public static function invoice(Company $company, array $input = self::INVOICE): string
    {
        $id = DocumentDrafts::create($company);
        GoldenDocuments::issue($company, $id, $input);

        return $id;
    }

    /** Koncept dobropisu k faktuře `$invoice` u téže zakázky. */
    public static function draft(Company $company, string $invoice): string
    {
        return DocumentDrafts::create($company, CreditNoteType::NAME, DocumentDrafts::load($company, $invoice)->job_id, $invoice);
    }

    /** @return array{line: int, quantity: string|null, amount: int|null} */
    public static function quantity(int $line, string $quantity): array
    {
        return ['line' => $line, 'quantity' => $quantity, 'amount' => null];
    }

    /** @return array{line: int, quantity: string|null, amount: int|null} */
    public static function amount(int $line, int $amount): array
    {
        return ['line' => $line, 'quantity' => null, 'amount' => $amount];
    }

    /** Akce řemeslníka firmy (vlastníka); `null` podpis = schválení bez podpisu. */
    public static function run(Company $company, IssueCreditNote $action, ?string $signature = Issuing::SIGNED): Result
    {
        app()->bind(SignatureVerifier::class, AcceptSignatures::class);

        return app(Actions::class)->run(Actor::tradesman($company->id, Proposals::tradesman($company)), $action, signature: $signature);
    }

    /**
     * Nový koncept dobropisu k `$invoice` vystavený s opravami `$corrections` a částkou `$payable`.
     *
     * @param  list<array{line: int, quantity: string|null, amount: int|null}>  $corrections
     */
    public static function issue(Company $company, string $invoice, array $corrections, int $payable): Result
    {
        return self::run($company, new IssueCreditNote(self::draft($company, $invoice), 1, $corrections, $payable, self::REASON));
    }
}
