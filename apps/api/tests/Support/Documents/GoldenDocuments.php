<?php

namespace Tests\Support\Documents;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\BusinessRegister\BusinessAddress;
use App\Domain\Company\Company;
use App\Domain\Documents\Document;
use App\Domain\Documents\Issuance\DocumentContent;
use App\Domain\Documents\Issuance\Issuance;
use App\Domain\Documents\Issuance\PaymentTerms;
use App\Domain\Documents\Totals\PaymentMethod;
use App\Domain\People\Actions\SetPersonBillingDetails;
use App\Support\Time\LocalDate;
use Carbon\CarbonImmutable;
use Tests\Support\Actions\RunStatement;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\People;
use UnexpectedValueException;

/**
 * Doklady vystavené skutečným `Issuance` z golden fixtures součtů ({@see GoldenTotals}) pro golden ISDOC a QR
 * platby: pevný okamžik vystavení, firma s údaji pro doklady, účet 19-2000145399/0800 a odběratel s fakturačními
 * údaji ({@see self::billedBuyer()}).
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
                $document = LockedAggregate::find(Document::class, $this->documentId);

                return Issuance::issue($context, $document, DocumentDrafts::reasoned($document, $this->content), CarbonImmutable::parse($this->issuedAt));
            }
        });

        return DocumentDrafts::load($company, $id);
    }

    /**
     * Zapíše zákazníkovi zakázky konceptu `$documentId` fakturační údaje golden dokladů: firmu s fakturačním názvem, IČO, DIČ a sídlem,
     * nebo (`$business = false`) soukromou osobu jen s adresou.
     */
    public static function billedBuyer(Company $company, string $documentId, bool $business = true): void
    {
        $person = Jobs::load($company, DocumentDrafts::load($company, $documentId)->job_id)->customer_person_id;
        $version = People::load($company, $person)['person']->version;
        $result = CompanyActions::run($company, $business
            ? SetPersonBillingDetails::withoutSignature($person, 'Stavby Lipová s.r.o.', new BusinessAddress('Lipová', '1522/53a', 'Hradec Králové', '50002', 'CZ'), '08812349', 'CZ08812349', $version)
            : SetPersonBillingDetails::withoutSignature($person, null, new BusinessAddress('Okružní', '5', 'Brno', '60200', 'CZ'), null, null, $version));
        $result->ok() || throw new UnexpectedValueException("Fakturační údaje se nezapsaly: {$result->reason}");
    }
}
