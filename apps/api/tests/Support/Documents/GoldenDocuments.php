<?php

namespace Tests\Support\Documents;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Company\Company;
use App\Domain\Documents\Document;
use App\Domain\Documents\Issuance\DocumentContent;
use App\Domain\Documents\Issuance\Issuance;
use App\Domain\Documents\Issuance\PaymentTerms;
use App\Domain\Documents\Snapshot\Parties;
use App\Domain\Documents\Totals\PaymentMethod;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\LocalDate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\Actions\RunStatement;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;

/**
 * Doklady vystavené skutečným `Issuance` z golden fixtures součtů ({@see GoldenTotals}) pro golden ISDOC a QR
 * platby: pevný okamžik vystavení, firma s údaji pro doklady a účet 19-2000145399/0800.
 */
final class GoldenDocuments
{
    /** Okamžik vystavení golden dokladů: 5. 11. 2026 10:00 v Praze. */
    public const string ISSUED_AT = '2026-11-05T09:00:00Z';

    /** Účet golden dokladů ve tvaru snímku. */
    public const array ACCOUNT = ['number' => '19-2000145399/0800', 'iban' => Issuing::ACCOUNT_IBAN];

    /** Firma s údaji pro doklady; plátce s DIČ. */
    public static function company(bool $vatPayer): Company
    {
        $company = Companies::create('Hájek podlahy');
        CompanyActions::run($company, new RunStatement(
            "update companies set ico = '12345678', dic = ?, vat_payer = ?, address_street = 'Dlouhá', address_building_number = '12', address_city = 'Praha', address_postal_code = '11000', address_country = 'CZ' where id = ?",
            [$vatPayer ? 'CZ12345678' : null, $vatPayer, $company->id],
        ));

        return $company;
    }

    /**
     * Vystaví koncept `$id` s obsahem z golden fixture součtů, se způsobem platby z fixture a účtem `$account`.
     *
     * @param  array<string, mixed>  $input  vstup golden fixture (`GoldenTotals`)
     * @param  array{number: string, iban: string}|null  $account
     */
    public static function issue(Company $company, string $id, array $input, string $issuedAt = self::ISSUED_AT, ?array $account = self::ACCOUNT): Document
    {
        /** @var list<array{description: string, quantity: string, unit: string, unit_price: int, vat_mode: string, vat_code: string|null}> $lines */
        $lines = $input['lines'];
        $totals = GoldenTotals::compute($input);
        $content = new DocumentContent(array_map(fn (array $line, int $index) => [
            'name' => $line['description'],
            'quantity' => $line['quantity'],
            'unit' => $line['unit'],
            'unit_price' => $line['unit_price'],
            'vat_code' => $line['vat_code'],
            'vat_mode' => $line['vat_mode'],
            'vat_rate_bp' => $totals->lines[$index]['vat_rate_bp'],
            'origin' => 'said',
            'price_list_item_id' => null,
        ], $lines, array_keys($lines)), $totals, (string) $input['price_basis'], LocalDate::fromString((string) $input['taxable_date']), new PaymentTerms(PaymentMethod::from((string) $input['payment_method']), bankAccount: $account));

        CompanyActions::run($company, new readonly class($id, $content, $issuedAt) implements Action, Free
        {
            public function __construct(private string $documentId, private DocumentContent $content, private string $issuedAt) {}

            public function handle(ActionContext $context): array
            {
                return Issuance::issue($context, LockedAggregate::find(Document::class, $this->documentId), $this->content, CarbonImmutable::parse($this->issuedAt));
            }
        });

        return DocumentDrafts::load($company, $id);
    }

    /**
     * Doklad § 92e v paměti, bez `Issuance`: vystavení ho bez DIČ odběratele odmítne (`buyer_vat_id_missing`) a snímek
     * odběratele DIČ zatím nenese (TODO(#48)). Položky jsou v konceptu, řada vznikne skutečným vystavením jiného
     * dokladu; stav, číslo, dny, platba se splatností 14 dní, součty a strany s účtem golden dokladů dostane jen model
     * v paměti, nic se neukládá. Řada je roku `now()`: volající nastaví čas na {@see self::ISSUED_AT}.
     *
     * @param  array<string, mixed>  $input  vstup golden fixture (`GoldenTotals`)
     */
    public static function inMemory(Company $company, array $input): Document
    {
        /** @var list<array{description: string, quantity: string, unit: string, unit_price: int, vat_mode: string, vat_code: string|null}> $lines */
        $lines = $input['lines'];
        $totals = GoldenTotals::compute($input);
        $id = DocumentDrafts::create($company);
        foreach ($lines as $index => $line) {
            CompanyActions::run($company, new RunStatement(
                "insert into document_lines (id, company_id, document_id, position, name, quantity, unit, unit_price, currency, vat_code, vat_mode, vat_rate_bp, origin) values (gen_random_uuid(), ?, ?, ?, ?, ?, ?, ?, 'CZK', ?, ?, ?, 'said')",
                [$company->id, $id, $index + 1, $line['description'], $line['quantity'], $line['unit'], $line['unit_price'], $line['vat_code'], $line['vat_mode'], $totals->lines[$index]['vat_rate_bp']],
            ));
        }
        DocumentDrafts::take($company);
        $document = DocumentDrafts::load($company, $id);
        $document->forceFill([
            'state' => Document::ISSUED,
            'series_id' => CompanyContext::run($company->id, fn () => DB::table('number_series')->value('id')),
            'number' => 1,
            'issued_at' => CarbonImmutable::parse(self::ISSUED_AT),
            'issue_date' => '2026-11-05',
            'due_date' => '2026-11-19',
            'payment_method' => (string) $input['payment_method'],
            'taxable_date' => (string) $input['taxable_date'],
            'price_basis' => (string) $input['price_basis'],
            'totals' => $totals->toArray(),
            'supplier_snapshot' => CompanyContext::run($company->id, fn () => Parties::supplier(Company::current(), self::ACCOUNT)),
            'buyer_snapshot' => ['name' => 'Jan Novák', 'dic' => 'CZ87654321'],
        ]);

        return $document;
    }
}
