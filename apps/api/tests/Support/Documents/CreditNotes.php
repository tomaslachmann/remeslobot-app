<?php

namespace Tests\Support\Documents;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Actions\SignatureVerifier;
use App\Domain\Company\Company;
use App\Domain\Documents\Actions\IssueCreditNote;
use App\Domain\Documents\Issuance\PaymentTerms;
use App\Domain\Documents\Types\CreditNote\CreditNoteType;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\Commands\IssueCreditNote\IssueCreditNoteCommand;
use App\Domain\Proposals\DeviceSignature;
use App\Domain\Quotes\Discount\Discount;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\Proposals;
use Tests\Support\Proposals\AcceptSignatures;
use Tests\Support\Proposals\SendAt;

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

    /** @return array{line: int, quantity: string|null, amount: int|null, amount_vat: string|null} */
    public static function quantity(int $line, string $quantity): array
    {
        return ['line' => $line, 'quantity' => $quantity, 'amount' => null, 'amount_vat' => null];
    }

    /**
     * Řečená částka: kolik zákazník dostane zpět, s DPH.
     *
     * @return array{line: int, quantity: string|null, amount: int|null, amount_vat: string|null}
     */
    public static function amount(int $line, int $amount): array
    {
        return ['line' => $line, 'quantity' => null, 'amount' => $amount, 'amount_vat' => null];
    }

    /**
     * Částka, o které řemeslník výslovně řekl, že je bez DPH.
     *
     * @return array{line: int, quantity: string|null, amount: int|null, amount_vat: string|null}
     */
    public static function amountWithoutVat(int $line, int $amount): array
    {
        return [...self::amount($line, $amount), 'amount_vat' => Discount::WITHOUT_VAT];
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
     * @param  list<array{line: int, quantity: string|null, amount: int|null, amount_vat: string|null}>  $corrections
     */
    public static function issue(Company $company, string $invoice, array $corrections, int $payable): Result
    {
        return self::run($company, IssueCreditNote::direct(self::draft($company, $invoice), 1, $corrections, $payable, self::REASON));
    }

    /** Místnost zákazníka zakázky faktury `$invoice`: SMS z jeho čísla, karta v ní patří k témuž zákazníkovi. */
    public static function room(Company $company, string $invoice): string
    {
        $phone = CompanyContext::run($company->id, fn () => DB::table('person_identifiers')->where('type', 'phone')
            ->where('person_id', DB::table('jobs')->where('id', DocumentDrafts::load($company, $invoice)->job_id)->value('customer_person_id'))->value('value_normalized'));

        return Proposals::room($company, (string) $phone);
    }

    /**
     * Vstup karty `issue_credit_note`: koncept dobropisu `$credit` ve verzi 1 s opravou „o hodinu víc“ (−650 Kč),
     * odeslání zákazníkovi SMS (#1447); `$input` pole přepíše.
     *
     * @param  array<string, mixed>  $input
     * @return array{type: string, input: array<string, mixed>}
     */
    public static function card(string $credit, array $input = []): array
    {
        return ['type' => IssueCreditNoteCommand::NAME, 'input' => [
            'document_id' => $credit,
            'expected_version' => 1,
            'corrections' => [self::quantity(2, '1')],
            'payable' => -65000,
            'reason' => self::REASON,
            'due_days' => PaymentTerms::DEFAULT_DUE_DAYS,
            'channel' => 'sms',
            'preview' => ['unsent' => null],
            ...$input,
        ]];
    }

    /**
     * Souhlas řemeslníka firmy s kartou `$proposal` (`null` podpis = bez podpisu, `$later` = zprávu odložil) a běh exekutoru návrhů. Falešný
     * ověřovač podpisů ({@see AcceptSignatures}) musí test navázat před prvním návrhem: exekutor si ho vezme dřív.
     */
    public static function approveCard(Company $company, string $proposal, ?string $signature = Issuing::SIGNED, bool $later = false): void
    {
        $hash = Proposals::load($company, $proposal)->payload_hash;
        Proposals::answer($company, Proposals::tradesman($company), $proposal, SendAt::chosen($company, $proposal, $later), $signature === null ? null : new DeviceSignature($hash, $signature));
        app(EventConsumers::class)->run();
    }
}
