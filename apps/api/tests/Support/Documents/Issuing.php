<?php

namespace Tests\Support\Documents;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Actions\SignatureVerifier;
use App\Domain\Company\Company;
use App\Domain\Dictation\Dictation;
use App\Domain\Dictation\Preview\Totals;
use App\Domain\Dictation\Preview\TotalsPreview;
use App\Domain\Documents\Actions\IssueDocument;
use App\Domain\Documents\Actions\ReviseInvoiceDraft;
use App\Domain\Documents\Document;
use App\Domain\Documents\Drafts\DraftLine;
use App\Domain\Documents\Issuance\DocumentContent;
use App\Domain\Documents\Issuance\PaymentTerms;
use App\Domain\Documents\Totals\PaymentMethod;
use App\Domain\Units\Unit;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Str;
use Tests\Support\Actions\RunStatement;
use Tests\Support\CompanyActions;
use Tests\Support\Dictation\PreviewBlocks;
use Tests\Support\Proposals\AcceptSignatures;
use UnexpectedValueException;

/**
 * Harness vystavení faktury z položek konceptu akcí `IssueDocument` (#1488): položky zapíše úprava konceptu
 * (`ReviseInvoiceDraft`, #1487), náhled je obsah z konceptu, jak ho řemeslník vidí ({@see DocumentContent::fromDraft()}),
 * a akce nese jeho částku a otisk, podepsaná testovacím podpisem. Diktát s blokem faktury zapsaný rovnou do tabulky
 * ({@see self::dictation()}) zbývá jen pro převod náhledu diktátu na položky (`DocumentContent::fromPreview()`, #1160).
 *
 * Bez zadaných platebních podmínek vystavuje v hotovosti s výchozí lhůtou ({@see self::terms()}): hotovostní doklad
 * nepotřebuje bankovní účet firmy, který bezhotovostní vystavení vyžaduje (#271), a položky harnessu jsou na celé
 * koruny, takže částka vyjde jako bezhotovostně. Způsob platby, splatnost a účet zkouší vlastní testy.
 */
final class Issuing
{
    public const string SIGNED = 'valid';

    /** IBAN účtu 19-2000145399/0800. */
    public const string ACCOUNT_IBAN = 'CZ6508000000192000145399';

    /** IBAN účtu 123/0600 (příklad ze specifikace QR platby). */
    public const string OTHER_IBAN = 'CZ9106000000000000000123';

    /**
     * Bankovní účet firmy s IBAN `$iban` zapsaný rovnou do tabulky, mimo akci s podpisem vlastníka; vrátí jeho ID.
     * Předčíslí, číslo a kód banky jsou části českého IBAN bez nul zleva, jak je vede `CzechAccountNumber`.
     */
    public static function bankAccount(Company $company, string $iban = self::ACCOUNT_IBAN, bool $default = true): string
    {
        $id = (string) Str::uuid7();
        $prefix = ltrim(substr($iban, 8, 6), '0');
        CompanyActions::run($company, new RunStatement(
            'insert into company_bank_accounts (id, company_id, prefix, number, bank_code, iban, is_default, created_at, updated_at) values (?, ?, ?, ?, ?, ?, ?, now(), now())',
            [$id, $company->id, $prefix === '' ? null : $prefix, ltrim(substr($iban, 14), '0'), substr($iban, 4, 4), $iban, $default],
        ));

        return $id;
    }

    /**
     * Skončený diktát s blokem faktury z řádků `row_id` → pole řádku ({@see PreviewBlocks}).
     *
     * @param  array<string, array<string, array<string, mixed>>>  $rows
     */
    public static function dictation(Company $company, array $rows): string
    {
        $id = (string) Str::uuid7();
        CompanyActions::run($company, new RunStatement(
            'insert into dictations (id, company_id, user_id, started_at, block, questions, finished_at, created_at, updated_at) values (?, ?, ?, now(), ?::jsonb, ?::jsonb, now(), now(), now())',
            [$id, $company->id, (string) Str::uuid7(), json_encode(PreviewBlocks::block($rows)->toArray()), '[]'],
        ));

        return $id;
    }

    /** Náhled částek diktátu, jak ho řemeslník vidí v diktátu, v hotovosti. */
    public static function dictationPreview(Company $company, string $dictationId): TotalsPreview
    {
        return CompanyContext::run($company->id, fn () => app(Totals::class)->current(Dictation::query()->findOrFail($dictationId)->block(), PaymentMethod::Cash))
            ?? throw new UnexpectedValueException('Diktát nemá náhled částek.');
    }

    /** Volná položka s řečenou cenou: 2 ks baterie po `$price` haléřích (výchozí 1 400 Kč), u neplátce bez sazby. */
    public static function freeRow(int $price = 140000, ?string $vatCode = null, bool $estimated = false): DraftLine
    {
        return new DraftLine('baterie', '2', Unit::Piece, $price, $vatCode, 'said', null, $estimated);
    }

    /**
     * Položka ceníku `$itemId` (Pokládka vinylu) za 20 m²: cenou ceníku `$listPrice` (výchozí 350 Kč), nebo řečenou
     * cenou `$said` s odkazem na položku ceníku.
     */
    public static function listedRow(string $itemId, ?int $said = null, ?string $vatCode = null, int $listPrice = 35000): DraftLine
    {
        return new DraftLine('Pokládka vinylu', '20', Unit::SquareMetre, $said ?? $listPrice, $vatCode, $said === null ? 'price_list' : 'said', $itemId);
    }

    /**
     * Přepíše položky konceptu `$documentId` (bez něj nového konceptu faktury) položkami `$rows` v aktuální verzi
     * konceptu; vrátí ID konceptu.
     *
     * @param  array<array-key, DraftLine>  $rows  klíče se nepoužijí
     */
    public static function draft(Company $company, array $rows, ?string $documentId = null): string
    {
        $documentId ??= DocumentDrafts::create($company);
        $result = CompanyActions::run($company, new ReviseInvoiceDraft($documentId, DocumentDrafts::load($company, $documentId)->version, array_values($rows)));

        return $result->ok() ? $documentId : throw new UnexpectedValueException('Položky konceptu se nezapsaly: '.$result->reason);
    }

    /** Podmínky, jak je vystavení firmy `$company` sestaví: s účtem `$bankAccountId`, bez něj s výchozím účtem firmy. */
    public static function terms(Company $company, PaymentMethod $method = PaymentMethod::Cash, int $dueDays = PaymentTerms::DEFAULT_DUE_DAYS, ?string $bankAccountId = null): PaymentTerms
    {
        return CompanyContext::run($company->id, fn () => PaymentTerms::resolve($method, $dueDays, $bankAccountId));
    }

    /** Náhled faktury z položek konceptu k dnešku firmy, jak ho řemeslník vidí, s podmínkami `$payment`. */
    public static function preview(Company $company, string $documentId, ?PaymentTerms $payment = null): DocumentContent
    {
        $payment ??= self::terms($company);

        return CompanyContext::run($company->id, fn () => DocumentContent::fromDraft(Document::query()->findOrFail($documentId), Company::current()->today(), $payment));
    }

    /**
     * Akce vystavení se vstupem z náhledu `$preview` s podmínkami `$payment` a účtem `$bankAccountId`, bez náhledu
     * z aktuálního náhledu konceptu; bez verze s aktuální verzí konceptu. Bez podmínek je to hotovost
     * ({@see self::terms()}) se zvoleným účtem.
     */
    public static function action(Company $company, string $documentId, ?DocumentContent $preview = null, ?int $version = null, ?PaymentTerms $payment = null, ?string $bankAccountId = null): IssueDocument
    {
        $payment ??= self::terms($company, bankAccountId: $bankAccountId);
        $preview ??= self::preview($company, $documentId, $payment);
        $version ??= DocumentDrafts::load($company, $documentId)->version;

        return new IssueDocument($documentId, $version, $preview->totals->payable, $preview->digest(), $payment->method, $payment->dueDays, $bankAccountId);
    }

    /**
     * Akce v hotovosti s ručně zadanou částkou a otiskem z aktuálního náhledu konceptu, takže neprojde jen to, co test
     * sám pokazil. Koncept bez úplného náhledu dostane otisk, který nesedí s ničím.
     */
    public static function input(Company $company, string $documentId, int $payable, ?string $digest = null): IssueDocument
    {
        try {
            $digest ??= self::preview($company, $documentId)->digest();
        } catch (Rejection) {
            $digest = str_repeat('0', 64);
        }

        return new IssueDocument($documentId, DocumentDrafts::load($company, $documentId)->version, $payable, $digest, PaymentMethod::Cash);
    }

    public static function run(Company $company, IssueDocument $action, ?string $signature = self::SIGNED, ?string $key = null): Result
    {
        app()->bind(SignatureVerifier::class, AcceptSignatures::class);

        return app(Actions::class)->run(Actor::system($company->id), $action, $key, $signature);
    }

    /**
     * Koncept faktury s položkami `$rows` vystavený z náhledu; vrátí výsledek akce.
     *
     * @param  array<array-key, DraftLine>  $rows  klíče se nepoužijí
     */
    public static function issue(Company $company, array $rows, ?string $documentId = null): Result
    {
        return self::run($company, self::action($company, self::draft($company, $rows, $documentId)));
    }
}
