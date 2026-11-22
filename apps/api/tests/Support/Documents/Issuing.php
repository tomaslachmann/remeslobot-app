<?php

namespace Tests\Support\Documents;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Actions\SignatureVerifier;
use App\Domain\Company\Company;
use App\Domain\Crystallization\Sentences\SentenceSlots;
use App\Domain\Crystallization\Slots\Slot;
use App\Domain\Crystallization\Slots\SlotValue;
use App\Domain\Dictation\Dictation;
use App\Domain\Dictation\Preview\Totals;
use App\Domain\Dictation\Preview\TotalsPreview;
use App\Domain\Documents\Actions\IssueDocument;
use App\Domain\Documents\Issuance\DocumentContent;
use App\Domain\Documents\Issuance\PaymentTerms;
use App\Domain\Documents\Totals\PaymentMethod;
use App\Domain\PriceList\Check\PreviewedPrice;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Str;
use Tests\Support\Actions\RunStatement;
use Tests\Support\CompanyActions;
use Tests\Support\Dictation\PreviewBlocks;
use Tests\Support\Proposals\AcceptSignatures;
use UnexpectedValueException;

/**
 * Harness vystavení dokladu z diktátu akcí `IssueDocument`: hotový diktát s blokem faktury zapsaný rovnou do
 * tabulky, náhled částek jako v diktátu a akce se vstupem z toho náhledu, podepsaná testovacím podpisem.
 *
 * Bez zadaných platebních podmínek vystavuje v hotovosti s výchozí lhůtou ({@see self::cash()}): hotovostní doklad
 * nepotřebuje bankovní účet firmy, který bude bezhotovostní vystavení vyžadovat (#271, část 3b), a řádky harnessu
 * jsou na celé koruny, takže částka vyjde jako bezhotovostně. Způsob platby a splatnost zkouší vlastní testy.
 */
final class Issuing
{
    public const string SIGNED = 'valid';

    /**
     * Skončený diktát s blokem faktury z řádků `row_id` → pole řádku ({@see PreviewBlocks}).
     *
     * @param  array<string, array<string, array<string, mixed>>>  $rows
     * @param  list<array<string, mixed>>|null  $questions  otázky po domluvení; `null` = diktát ještě běží
     * @param  string|null  $who  člověk z kontextu firmy ve slotu „komu“
     */
    public static function dictation(Company $company, array $rows, ?array $questions = [], ?string $who = null): string
    {
        $id = (string) Str::uuid7();
        $block = PreviewBlocks::block($rows);
        if ($who !== null) {
            $block = $block->with(Slot::empty(SentenceSlots::WHO)->changed(new SlotValue(['kind' => 'person', 'person_id' => $who])));
        }
        CompanyActions::run($company, new RunStatement(
            'insert into dictations (id, company_id, user_id, started_at, block, questions, finished_at, created_at, updated_at) values (?, ?, ?, now(), ?::jsonb, ?::jsonb, '.($questions === null ? 'null' : 'now()').', now(), now())',
            [$id, $company->id, (string) Str::uuid7(), json_encode($block->toArray()), $questions === null ? null : json_encode($questions)],
        ));

        return $id;
    }

    /** Volná položka neplátce: 2 ks po 1 400 Kč, k úhradě 2 800 Kč. */
    public static function freeRow(): array
    {
        return ['item' => PreviewBlocks::free(), 'quantity' => PreviewBlocks::quantity(2), 'unit' => PreviewBlocks::unit('piece'), 'price' => PreviewBlocks::price(140000)];
    }

    /** Řádek s položkou ceníku `$itemId` za 20 m², bez řečené ceny nebo s ní. */
    public static function listedRow(string $itemId, ?int $said = null): array
    {
        return ['item' => PreviewBlocks::listed($itemId), 'quantity' => PreviewBlocks::quantity(20), 'unit' => PreviewBlocks::unit('square_metre'), ...($said === null ? [] : ['price' => PreviewBlocks::price($said)])];
    }

    /** Hotovost s výchozí lhůtou splatnosti. */
    public static function cash(): PaymentTerms
    {
        return new PaymentTerms(PaymentMethod::Cash);
    }

    /** Náhled částek diktátu, jak ho řemeslník vidí, se způsobem platby z `$payment`. */
    public static function preview(Company $company, string $dictationId, ?PaymentTerms $payment = null): TotalsPreview
    {
        $method = ($payment ?? self::cash())->method;

        return CompanyContext::run($company->id, fn () => app(Totals::class)->current(Dictation::query()->findOrFail($dictationId)->block(), $method))
            ?? throw new UnexpectedValueException('Diktát nemá náhled částek.');
    }

    /** Akce vystavení se vstupem z náhledu `$preview` s podmínkami `$payment`, bez něj z aktuálního náhledu diktátu. */
    public static function action(Company $company, string $documentId, string $dictationId, ?TotalsPreview $preview = null, int $version = 1, ?PaymentTerms $payment = null): IssueDocument
    {
        $payment ??= self::cash();
        $preview ??= self::preview($company, $dictationId, $payment);
        $prices = array_map(fn (string $rowId, PreviewedPrice $price) => ['row_id' => $rowId, 'item_id' => $price->itemId, 'unit_price' => $price->unitPrice], array_keys($preview->listPrices), $preview->listPrices);

        return new IssueDocument($documentId, $version, $dictationId, $prices, $preview->totals->payable, self::digest($company, $preview, $payment), $payment->method, $payment->dueDays);
    }

    /**
     * Akce s ručně zadanými cenami ceníku a částkou; otisk je z aktuálního náhledu diktátu, takže neprojde jen to,
     * co test sám pokazil. Diktát bez úplného náhledu dostane otisk, který nesedí s ničím.
     *
     * @param  list<array{row_id: string, item_id: string, unit_price: int}>  $prices
     */
    public static function input(Company $company, string $documentId, string $dictationId, array $prices, int $payable): IssueDocument
    {
        try {
            $digest = self::digest($company, self::preview($company, $dictationId));
        } catch (Rejection|UnexpectedValueException) {
            $digest = str_repeat('0', 64);
        }

        return new IssueDocument($documentId, 1, $dictationId, $prices, $payable, $digest, PaymentMethod::Cash);
    }

    /** Otisk náhledu, který řemeslník viděl, s podmínkami `$payment`. */
    public static function digest(Company $company, TotalsPreview $preview, ?PaymentTerms $payment = null): string
    {
        return DocumentContent::fromPreview($preview, $company->today(), $payment ?? self::cash())->digest();
    }

    public static function run(Company $company, IssueDocument $action, ?string $signature = self::SIGNED, ?string $key = null): Result
    {
        app()->bind(SignatureVerifier::class, AcceptSignatures::class);

        return app(Actions::class)->run(Actor::system($company->id), $action, $key, $signature);
    }

    /** Koncept faktury vystavený z diktátu s řádky `$rows`; vrátí výsledek akce. */
    public static function issue(Company $company, array $rows, ?string $documentId = null): Result
    {
        $documentId ??= DocumentDrafts::create($company);

        return self::run($company, self::action($company, $documentId, self::dictation($company, $rows)));
    }
}
