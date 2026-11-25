<?php

namespace Tests\Support\Documents;

use App\Domain\Actions\Result;
use App\Domain\Company\Company;
use App\Domain\Documents\Actions\ReviseInvoiceDraft;
use App\Domain\Documents\Document;
use App\Domain\Documents\Drafts\DraftLine;
use App\Domain\Documents\Issuance\DocumentContent;
use App\Domain\Documents\Issuance\PaymentTerms;
use App\Domain\Documents\Totals\PaymentMethod;
use App\Domain\Units\Unit;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\LocalDate;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Actions\RunStatement;
use Tests\Support\CompanyActions;

/**
 * Harness pro úpravu položek konceptu faktury ({@see ReviseInvoiceDraft}, #1487) a čtení obsahu z nich
 * ({@see DocumentContent::fromDraft()}).
 */
final class DraftRevisions
{
    /** Sloupce položky konceptu, které úprava zapisuje a vystavení převezme. */
    private const array COLUMNS = ['position', 'name', 'quantity', 'unit', 'unit_price', 'vat_code', 'vat_mode', 'vat_rate_bp', 'origin', 'price_list_item_id', 'vat_estimated'];

    /** Firma se stane plátcem DPH (výchozí firma testů je neplátce s cenami bez DPH). */
    public static function payer(Company $company): void
    {
        CompanyActions::run($company, new RunStatement('update companies set vat_payer = true where id = ?', [$company->id]));
    }

    /** Položka konceptu; výchozí je 20 m² pokládky po 350 Kč s řečenou cenou. */
    public static function line(?string $vatCode = null, string $name = 'Pokládka vinylu', string $quantity = '20', int $unitPrice = 35000, Unit $unit = Unit::SquareMetre, string $origin = 'said', ?string $itemId = null, bool $estimated = false): DraftLine
    {
        return new DraftLine($name, $quantity, $unit, $unitPrice, $vatCode, $origin, $itemId, $estimated);
    }

    /** @param  list<DraftLine>  $lines */
    public static function revise(Company $company, string $id, int $version, array $lines, ?string $key = null): Result
    {
        return CompanyActions::run($company, new ReviseInvoiceDraft($id, $version, $lines), $key);
    }

    /**
     * Uložené položky dokladu v pořadí, jen sloupce obsahu.
     *
     * @return list<array<string, mixed>>
     */
    public static function stored(Company $company, string $id): array
    {
        return CompanyContext::run($company->id, fn () => DB::table('document_lines')->where('document_id', $id)->orderBy('position')
            ->get(self::COLUMNS)->map(fn (object $row) => (array) $row)->values()->all());
    }

    /** Obsah z položek konceptu ke dni plnění `$taxableDate` (výchozí dnešek firmy), placený v hotovosti. */
    public static function content(Company $company, string $id, ?LocalDate $taxableDate = null): DocumentContent
    {
        return CompanyContext::run($company->id, fn () => DocumentContent::fromDraft(
            Document::query()->findOrFail($id),
            $taxableDate ?? Company::current()->today(),
            new PaymentTerms(PaymentMethod::Cash),
        ));
    }

    /**
     * Položku konceptu zapíše rovnou do `document_lines`, mimo úpravu: tak vznikne koncept, jaký by úprava dnes odmítla
     * (sazba, která mezitím skončila).
     */
    public static function storeLine(Company $company, string $id, string $vatCode): void
    {
        CompanyActions::run($company, new RunStatement(
            "insert into document_lines (id, company_id, document_id, position, name, quantity, unit, unit_price, currency, vat_code, vat_mode, vat_rate_bp, origin)
             values (?, ?, ?, 1, 'Pokládka vinylu', 20, 'square_metre', 35000, 'CZK', ?, 'standard', 1000, 'said')",
            [(string) Str::uuid7(), $company->id, $id, $vatCode],
        ));
    }

    /** Odpojí firmu od plátcovství DPH (koncept zůstane se sazbami). */
    public static function nonPayer(Company $company): void
    {
        CompanyActions::run($company, new RunStatement('update companies set vat_payer = false where id = ?', [$company->id]));
    }
}
