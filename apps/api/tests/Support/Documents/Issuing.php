<?php

namespace Tests\Support\Documents;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Actions\SignatureVerifier;
use App\Domain\Company\Company;
use App\Domain\Dictation\Dictation;
use App\Domain\Dictation\Preview\Totals;
use App\Domain\Dictation\Preview\TotalsPreview;
use App\Domain\Documents\Actions\IssueDocument;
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
 */
final class Issuing
{
    public const string SIGNED = 'valid';

    /**
     * Skončený diktát s blokem faktury z řádků `row_id` → pole řádku ({@see PreviewBlocks}).
     *
     * @param  array<string, array<string, array<string, mixed>>>  $rows
     * @param  list<array<string, mixed>>|null  $questions  otázky po domluvení; `null` = diktát ještě běží
     */
    public static function dictation(Company $company, array $rows, ?array $questions = []): string
    {
        $id = (string) Str::uuid7();
        CompanyActions::run($company, new RunStatement(
            'insert into dictations (id, company_id, user_id, started_at, block, questions, finished_at, created_at, updated_at) values (?, ?, ?, now(), ?::jsonb, ?::jsonb, '.($questions === null ? 'null' : 'now()').', now(), now())',
            [$id, $company->id, (string) Str::uuid7(), json_encode(PreviewBlocks::block($rows)->toArray()), $questions === null ? null : json_encode($questions)],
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

    /** Náhled částek diktátu, jak ho řemeslník vidí. */
    public static function preview(Company $company, string $dictationId): TotalsPreview
    {
        return CompanyContext::run($company->id, fn () => app(Totals::class)->current(Dictation::query()->findOrFail($dictationId)->block()))
            ?? throw new UnexpectedValueException('Diktát nemá náhled částek.');
    }

    /** Akce vystavení se vstupem z náhledu `$preview`, bez něj z aktuálního náhledu diktátu. */
    public static function action(Company $company, string $documentId, string $dictationId, ?TotalsPreview $preview = null, int $version = 1): IssueDocument
    {
        $preview ??= self::preview($company, $dictationId);
        $prices = array_map(fn (string $rowId, PreviewedPrice $price) => ['row_id' => $rowId, 'item_id' => $price->itemId, 'unit_price' => $price->unitPrice], array_keys($preview->listPrices), $preview->listPrices);

        return new IssueDocument($documentId, $version, $dictationId, $prices, $preview->totals->payable);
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
