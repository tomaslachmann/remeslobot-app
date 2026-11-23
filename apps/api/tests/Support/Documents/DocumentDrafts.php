<?php

namespace Tests\Support\Documents;

use App\Domain\Company\Company;
use App\Domain\Documents\Actions\CreateDocumentDraft;
use App\Domain\Documents\Document;
use App\Domain\Documents\Issuance\DocumentContent;
use App\Domain\Documents\Issuance\PaymentTerms;
use App\Domain\Documents\Totals\DocumentTotals;
use App\Domain\Documents\Totals\LineItem;
use App\Domain\Documents\Totals\PaymentMethod;
use App\Domain\Documents\Types\Invoice\InvoiceType;
use App\Domain\Documents\VatRates\VatRateSchedule;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use App\Support\Time\LocalDate;
use Illuminate\Support\Facades\DB;
use Tests\Support\Actions\IssueDocumentContent;
use Tests\Support\Actions\RunStatement;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\People;
use UnexpectedValueException;

/**
 * Harness pro testy dokladů. Vystavení tu běží skutečným `Issuance` s pevným obsahem ({@see self::issue()});
 * vystavení z diktátu akcí `IssueDocument` má {@see Issuing}.
 */
final class DocumentDrafts
{
    /** Sloupce úplného vystaveného dokladu na konci řetězu pečetí jako výrazy SQL ({@see self::issued()}). */
    private const array ISSUED = [
        'state' => "'issued'",
        'issued_at' => 'now()',
        'taxable_date' => 'current_date',
        // Místní den okamžiku `now()` v pásmu firmy, jak ho trigger `protect_document` ověří.
        'issue_date' => '(now() at time zone (select timezone from companies where id = company_id))::date',
        'due_date' => '(now() at time zone (select timezone from companies where id = company_id))::date + 14',
        'payment_method' => "'cash'",
        'price_basis' => "'net'",
        'supplier_snapshot' => "'{}'",
        'buyer_snapshot' => "'{}'",
        'totals' => "'{}'",
        'seal_no' => '(select coalesce(max(seal_no), 0) + 1 from documents)',
        'seal_hash' => "repeat('a', 64)",
        'prev_seal_hash' => '(select seal_hash from documents where seal_no is not null order by seal_no desc limit 1)',
    ];

    private static int $phones = 0;

    /** Zakázka nového zákazníka; bez telefonu dostane každá jiný. */
    public static function job(Company $company, ?string $phone = null): string
    {
        return Jobs::create($company, People::create($company, 'Jan Novák', $phone ?? '7771'.str_pad((string) ++self::$phones, 5, '0', STR_PAD_LEFT)));
    }

    /**
     * Koncept typu `$type` u zakázky `$job`, bez ní u nové zakázky. Firma bez údajů pro doklady je dostane
     * ({@see self::withDocumentDetails()}), aby koncept šel vystavit.
     */
    public static function create(Company $company, string $type = InvoiceType::NAME, ?string $job = null, ?string $original = null): string
    {
        self::withDocumentDetails($company);
        $result = CompanyActions::run($company, new CreateDocumentDraft($job ?? self::job($company), $type, $original));

        return CompanyActions::string($result->data['document_id'] ?? null, 'Akce nevrátila ID dokladu: '.$result->reason);
    }

    /**
     * Povinné údaje dodavatele pro vystavení (`RequiredDetails`): jméno firma má, doplní se IČO, DIČ a sídlo.
     * Firmy, které údaje už mají (test je nastavil sám), se to netýká.
     */
    public static function withDocumentDetails(Company $company): void
    {
        CompanyActions::run($company, new RunStatement(
            "update companies set ico = '12345678', dic = 'CZ12345678', address_street = 'Dlouhá', address_building_number = '12', address_city = 'Praha', address_postal_code = '11000', address_country = 'CZ' where id = ? and ico is null",
            [$company->id],
        ));
    }

    public static function load(Company $company, string $id): Document
    {
        return CompanyContext::run($company->id, fn () => Document::query()->findOrFail($id));
    }

    /**
     * Posune řadu faktur firmy na `$next` pod vlastníkem schématu, mimo trigger, který dovolí jen posun o jedna.
     * Změnu vidí jen testy bez obalující transakce (Integration).
     */
    public static function moveInvoiceSeries(Company $company, int $next): void
    {
        DB::connection(Connections::OWNER)->transaction(function ($owner) use ($company, $next) {
            $owner->statement('set local session_replication_role = replica');
            $owner->table('number_series')->where('company_id', $company->id)->where('doc_type', InvoiceType::NAME)->update(['next_no' => $next]);
        });
    }

    /** Vystaví novou fakturu u nové zakázky a vrátí její číslo: další číslo řady faktur letošního roku firmy. */
    public static function take(Company $company): int
    {
        return self::issue($company, self::create($company));
    }

    /** Vystaví koncept s pevným obsahem ({@see self::content()}); vrátí číslo z řady. */
    public static function issue(Company $company, string $id): int
    {
        $result = CompanyActions::run($company, new IssueDocumentContent($id));
        $number = $result->data['number'] ?? null;

        return is_int($number) ? $number : throw new UnexpectedValueException('Doklad se nevystavil: '.$result->reason);
    }

    /**
     * Přiřazení pro `update documents set …`, kterým příkaz SQL udělá z konceptu vystavený doklad mimo cestu
     * vystavení: zkouška pojistek databáze. Řadu a číslo doplní test, výchozí výrazy přepíše v `$columns`.
     *
     * @param  array<string, string>  $columns  sloupec → výraz SQL
     */
    public static function issued(array $columns): string
    {
        $columns = [...self::ISSUED, ...$columns];

        return implode(', ', array_map(fn (string $column, string $value) => "{$column} = {$value}", array_keys($columns), $columns));
    }

    /**
     * Obsah s jednou položkou v režimu `$vatMode` (výchozí neplátce): 20 m² po 350 Kč, placený v hotovosti se splatností
     * 14 dní. S `$lumpSum` (haléře) je to 1 m² za tuto cenu, ať test plateb zvolí částku k úhradě.
     */
    public static function content(string $vatMode = 'non_payer', ?int $lumpSum = null): DocumentContent
    {
        $line = $lumpSum === null ? new LineItem('20.000', 35000, $vatMode) : new LineItem('1.000', $lumpSum, $vatMode);
        $date = LocalDate::fromString('2026-11-05');

        return new DocumentContent([[
            'name' => 'Pokládka vinylu',
            'quantity' => $line->quantity,
            'unit' => 'square_metre',
            'unit_price' => $line->unitPrice,
            'vat_code' => null,
            'vat_mode' => $line->vatMode,
            'vat_rate_bp' => 0,
            'origin' => 'said',
            'price_list_item_id' => null,
        ]], DocumentTotals::compute([$line], 'net', $date, PaymentMethod::Cash, new VatRateSchedule([])), 'net', $date, new PaymentTerms(PaymentMethod::Cash));
    }

    /**
     * Obsah s důvodem opravy {@see CreditNotes::REASON}, když doklad `$document` jiný opravuje a obsah důvod nemá:
     * databáze vystavený opravný doklad bez důvodu nepřijme (`documents_correction_reason_required_check`).
     */
    public static function reasoned(Document $document, DocumentContent $content): DocumentContent
    {
        if ($document->original_document_id === null || $content->correctionReason !== null) {
            return $content;
        }

        return new DocumentContent($content->lines, $content->totals, $content->priceBasis, $content->taxableDate, $content->payment, CreditNotes::REASON);
    }

    /** Položka dokladu zapsaná přímo do tabulky, mimo cestu vystavení. */
    public static function addLine(Company $company, string $id, int $position = 1): void
    {
        CompanyActions::run($company, new RunStatement(
            "insert into document_lines (id, company_id, document_id, position, name, quantity, unit, unit_price, currency, vat_mode, vat_rate_bp, origin) values (gen_random_uuid(), ?, ?, ?, 'Pokládka vinylu', 20, 'square_metre', 35000, 'CZK', 'non_payer', 0, 'said')",
            [$company->id, $id, $position],
        ));
    }

    /** Vystavený doklad s položkou: firma má řádek ve všech tabulkách dokladů. */
    public static function issuedWithLine(Company $company): string
    {
        $id = self::create($company);
        self::issue($company, $id);

        return $id;
    }

    /** Řádky tabulky dokladů ve firmě. */
    public static function count(Company $company, string $table = 'documents'): int
    {
        return CompanyActions::count($company, $table);
    }
}
