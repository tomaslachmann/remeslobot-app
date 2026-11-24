<?php

namespace Tests\Support\Documents;

use App\Domain\Company\Company;
use App\Domain\Documents\Actions\IssueCreditNote;
use App\Domain\Documents\Document;
use App\Domain\Documents\Pdf\PdfRenderers;
use App\Domain\Documents\Printing\DocumentPdf;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\Pdf\Poppler;
use UnexpectedValueException;

/**
 * Skutečné doklady pro PDF (#1450): vystavené přes golden harness ({@see GoldenDocuments}) s položkami ze vzorových
 * prací a vyrenderované Typstem z obrazu. Data jsou smyšlená.
 */
final class PdfDocuments
{
    /** Vzorové práce: název, jednotka, množství, cena za jednotku v haléřích. */
    private const array WORKS = [
        ['Pokládka vinylové podlahy včetně podložky', 'square_metre', '18.500', 34900],
        ['Broušení a lakování parket, tři vrstvy', 'square_metre', '24.000', 28000],
        ['Demontáž staré podlahy a odvoz suti', 'lump_sum', '1.000', 450000],
        ['Montáž soklových lišt', 'metre', '42.000', 9500],
        ['Vyrovnání podkladu samonivelační stěrkou', 'square_metre', '18.500', 21000],
        ['Práce navíc podle dohody na místě', 'hour', '3.500', 65000],
    ];

    /**
     * Vstup golden fixture `$fixture` s `$count` položkami ze vzorových prací v režimu DPH fixture; kódy sazeb
     * `$codes` se u režimu standard střídají.
     *
     * @param  list<string>  $codes
     * @return array<string, mixed>
     */
    public static function input(string $fixture, int $count, array $codes = ['standard']): array
    {
        $input = GoldenTotals::all()[$fixture]['input'];
        $mode = $input['lines'][0]['vat_mode'];
        $input['lines'] = array_map(function (int $i) use ($mode, $codes, $count) {
            [$name, $unit, $quantity, $price] = self::WORKS[$i % count(self::WORKS)];

            // Pořadové číslo jen u dokladu delšího než vzorové práce, kde pomáhá kontrole stránkování.
            $description = $count > count(self::WORKS) ? sprintf('%s (%d)', $name, $i + 1) : $name;

            return ['description' => $description, 'quantity' => $quantity, 'unit' => $unit, 'unit_price' => $price,
                'vat_mode' => $mode, 'vat_code' => $mode === 'standard' ? $codes[$i % count($codes)] : null];
        }, range(0, $count - 1));

        return $input;
    }

    /**
     * Vystavený doklad s obsahem `$input`; `$business` určí, zda je odběratel firma s IČO a DIČ.
     *
     * @param  array<string, mixed>  $input
     * @return array{0: Company, 1: Document}
     */
    public static function issue(bool $vatPayer, array $input, bool $business = true): array
    {
        $company = GoldenDocuments::company($vatPayer);
        $id = DocumentDrafts::create($company);
        GoldenDocuments::billedBuyer($company, $id, $business);

        return [$company, GoldenDocuments::issue($company, $id, $input)];
    }

    /**
     * Dobropis k vystavené faktuře `$invoice` firmy `$company` vystavený akcí řemeslníka; bez `$corrections` opraví
     * celé množství všech položek a k úhradě je zrcadlo faktury.
     *
     * @param  list<array{line: int, quantity: string|null, amount: int|null}>|null  $corrections
     */
    public static function creditNote(Company $company, Document $invoice, ?array $corrections = null, ?int $payable = null, string $reason = CreditNotes::REASON): Document
    {
        $lines = CompanyContext::run($company->id, fn () => DB::table('document_lines')->where('document_id', $invoice->id)->orderBy('position')->pluck('quantity')->all());
        $corrections ??= array_map(fn (int $i) => CreditNotes::quantity($i + 1, (string) $lines[$i]), array_keys($lines));
        $payable ??= -(int) ($invoice->totals['payable'] ?? 0);
        $result = CreditNotes::run($company, IssueCreditNote::direct(CreditNotes::draft($company, $invoice->id), 1, $corrections, $payable, $reason));
        $result->ok() || throw new UnexpectedValueException("Dobropis se nevystavil: {$result->reason}");

        return DocumentDrafts::load($company, (string) $result->data['document_id']);
    }

    public static function pdf(Company $company, Document $document): string
    {
        return app(PdfRenderers::class)->get('typst')->render(CompanyContext::run($company->id, fn () => DocumentPdf::source($document)));
    }

    /** Nejmenší počet položek fixture, kdy blok součtů a platby přejde na druhou stranu. */
    public static function boundary(bool $vatPayer, string $fixture): int
    {
        [$low, $high] = [1, 40];
        while ($low < $high) {
            $middle = intdiv($low + $high, 2);
            $pages = Poppler::pages(self::pdf(...self::issue($vatPayer, self::input($fixture, $middle))));
            [$low, $high] = $pages > 1 ? [$low, $middle] : [$middle + 1, $high];
        }

        return $low;
    }
}
