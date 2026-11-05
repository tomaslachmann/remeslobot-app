<?php

namespace Tests\Support;

use App\Domain\Actions\Action;
use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Actions\SignatureVerifier;
use App\Domain\Company\Company;
use App\Domain\PriceList\Actions\AddPriceListItem;
use App\Domain\PriceList\Actions\ChangePriceListItemPrice;
use App\Domain\PriceList\Actions\ConfirmPriceListItem;
use App\Domain\PriceList\PriceListItem;
use App\Domain\PriceList\PriceListItemOrigin;
use App\Support\Tenancy\CompanyContext;
use Tests\Support\Proposals\AcceptSignatures;

/**
 * Harness pro testy ceníku: přidání, podepsané potvrzení a změna ceny za řemeslníka. Podpis je
 * falešný ({@see AcceptSignatures}), platný je jen {@see self::SIGNED}.
 */
final class PriceList
{
    public const string SIGNED = 'valid';

    public const string USER = '0194f1d2-7c1e-7a3b-9c4d-5e6f7a8b9c0e';

    public static function acceptSignatures(): void
    {
        AcceptSignatures::$messages = [];
        app()->bind(SignatureVerifier::class, AcceptSignatures::class);
    }

    public static function add(Company $company, string $name = 'Pokládka vinylu', string $unit = 'square_metre', int $price = 35000, string $basis = 'net', ?string $vatCode = null, PriceListItemOrigin $origin = PriceListItemOrigin::Dictation): Result
    {
        return self::run($company, new AddPriceListItem($name, $unit, $price, $basis, $vatCode, $origin));
    }

    /** Přidaná nepotvrzená položka; vrátí její ID. */
    public static function item(Company $company, string $name = 'Pokládka vinylu', int $price = 35000): string
    {
        return CompanyActions::string(self::add($company, $name, price: $price)->data['item_id'] ?? null, 'Položka nevznikla.');
    }

    /** Přidaná a podepsaně potvrzená položka ve verzi 2; vrátí její ID. */
    public static function confirmedItem(Company $company, string $name = 'Pokládka vinylu', int $price = 35000): string
    {
        $id = self::item($company, $name, $price);
        self::confirm($company, $id);

        return $id;
    }

    public static function confirm(Company $company, string $id, int $version = 1, ?string $signature = self::SIGNED, ?Actor $actor = null): Result
    {
        return self::run($company, new ConfirmPriceListItem($id, $version), $signature, $actor);
    }

    public static function changePrice(Company $company, string $id, int $price, int $version = 2, ?string $signature = self::SIGNED, ?Actor $actor = null, PriceListItemOrigin $origin = PriceListItemOrigin::Manual): Result
    {
        return self::run($company, new ChangePriceListItemPrice($id, $version, $price, $origin), $signature, $actor);
    }

    public static function load(Company $company, string $id): PriceListItem
    {
        return CompanyContext::run($company->id, fn () => PriceListItem::query()->findOrFail($id));
    }

    public static function run(Company $company, Action $action, ?string $signature = null, ?Actor $actor = null, ?string $key = null): Result
    {
        return app(Actions::class)->run($actor ?? Actor::tradesman($company->id, self::USER), $action, $key, $signature);
    }
}
