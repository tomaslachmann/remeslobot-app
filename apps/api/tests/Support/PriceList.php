<?php

namespace Tests\Support;

use App\Domain\Actions\Action;
use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Actions\SignatureVerifier;
use App\Domain\Company\Company;
use App\Domain\Events\EventConsumers;
use App\Domain\PriceList\Actions\AddPriceListItem;
use App\Domain\PriceList\Actions\ChangePriceListItemPrice;
use App\Domain\PriceList\Actions\ConfirmPriceListItem;
use App\Domain\PriceList\Actions\CorrectPriceListItem;
use App\Domain\PriceList\Actions\EditConfirmedPriceListItem;
use App\Domain\PriceList\Actions\RetirePriceListItem;
use App\Domain\PriceList\PriceListItem;
use App\Domain\PriceList\PriceListItemOrigin;
use App\Domain\Proposals\Commands\ConfirmPriceListItem\ConfirmPriceListItemCommand;
use App\Domain\Proposals\DeviceSignature;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Str;
use Tests\Support\Actions\RunStatement;
use Tests\Support\Proposals\AcceptSignatures;

/**
 * Harness pro testy ceníku: přidání, oprava, podepsané potvrzení, změna ceny, úprava a vyřazení za člena firmy. Podpis je
 * falešný ({@see AcceptSignatures}), platný je jen {@see self::SIGNED}; akce z kontextu podpis nečtou,
 * takže jim nevadí, že ho dostanou jen po ověření. Skutečný klíč má `PriceListDeviceSignatureTest`.
 */
final class PriceList
{
    public const string SIGNED = 'valid';

    /** @var array<string, string> člen podle firmy; firma je v každém testu nová */
    private static array $members = [];

    public static function acceptSignatures(): void
    {
        AcceptSignatures::$messages = [];
        app()->bind(SignatureVerifier::class, AcceptSignatures::class);
    }

    /** Skutečný člen firmy s rolí `member`; vrátí ID uživatele. */
    public static function member(Company $company): string
    {
        if (! isset(self::$members[$company->id])) {
            $user = Companies::user();
            Companies::addMember($company, $user, 'member');
            self::$members[$company->id] = $user->id;
        }

        return self::$members[$company->id];
    }

    public static function add(Company $company, string $name = 'Pokládka vinylu', string $unit = 'square_metre', int $price = 35000, ?string $vatCode = null, PriceListItemOrigin $origin = PriceListItemOrigin::Dictation, ?Actor $actor = null): Result
    {
        return self::run($company, new AddPriceListItem($name, $unit, $price, $vatCode, $origin), actor: $actor);
    }

    /** @return list<PriceListItem> všechny položky ceníku firmy v pořadí vzniku */
    public static function all(string $companyId): array
    {
        return CompanyContext::run($companyId, fn () => PriceListItem::query()->orderBy('created_at')->orderBy('id')->get()->all());
    }

    /** Přidaná nepotvrzená položka; vrátí její ID. Bez `$actor` ji přidá člen z {@see self::member()}. */
    public static function item(Company $company, string $name = 'Pokládka vinylu', int $price = 35000, ?Actor $actor = null): string
    {
        return CompanyActions::string(self::add($company, $name, price: $price, actor: $actor)->data['item_id'] ?? null, 'Položka nevznikla.');
    }

    /**
     * Přidaná a podepsaně potvrzená položka ve verzi 2; vrátí její ID. S `$actor` (třeba řemeslníkem scény) firma
     * nedostane druhého člena, takže zůstane jasné, čí kalendář Bára říká.
     */
    public static function confirmedItem(Company $company, string $name = 'Pokládka vinylu', int $price = 35000, ?Actor $actor = null): string
    {
        $id = self::item($company, $name, $price, $actor);
        self::confirm($company, $id, actor: $actor);

        return $id;
    }

    /**
     * Tvrzení `price` odpovědi zákazníkovi z nově potvrzené položky (12 m²): nový údaj, který bez dohody o cenách pošle
     * odpověď na kartu, i vedle údaje, který zákazník zná (#1990).
     *
     * @return array{kind: string, price_item_id: string, quantity: int}
     */
    public static function replyClaim(Company $company, ?Actor $actor = null): array
    {
        self::acceptSignatures();

        return ['kind' => 'price', 'price_item_id' => self::confirmedItem($company, actor: $actor), 'quantity' => 12];
    }

    public static function confirm(Company $company, string $id, int $version = 1, ?string $signature = self::SIGNED, ?Actor $actor = null): Result
    {
        return self::run($company, ConfirmPriceListItem::direct($id, $version), $signature, $actor);
    }

    /** Nastaví plátcovství firmy mimo akci. */
    public static function vatPayer(Company $company, bool $payer): void
    {
        self::run($company, new RunStatement('update companies set vat_payer = ? where id = ?', [$payer ? 'true' : 'false', $company->id]));
    }

    /**
     * Nová firma, která je plátce, s nepotvrzenou položkou se základní sazbou.
     *
     * @return array{Company, string} firma a ID položky
     */
    public static function payerItem(): array
    {
        [$company] = Companies::two();
        self::vatPayer($company, true);

        return [$company, CompanyActions::string(self::add($company, vatCode: 'standard')->data['item_id'] ?? null, 'Položka nevznikla.')];
    }

    /**
     * Příkaz návrhu „Uložit do ceníku?“ položky `$itemId` ve verzi `$version` se sazbou `$vatCode`.
     *
     * @return array{type: string, input: array<string, mixed>}
     */
    public static function confirmCommand(string $itemId, ?string $vatCode = 'standard', int $version = 1): array
    {
        return ['type' => ConfirmPriceListItemCommand::NAME, 'input' => ['item_id' => $itemId, 'expected_version' => $version, 'vat_code' => $vatCode]];
    }

    /** Souhlas s návrhem `$approval` s platným podpisem (falešný ověřovatel) a běh exekutoru. */
    public static function approveSigned(Company $company, string $approval, ?string $userId = null): void
    {
        $hash = Proposals::load($company, $approval)->payload_hash;
        Proposals::answer($company, $userId ?? self::member($company), $approval, ['decision' => 'approve'], new DeviceSignature($hash, self::SIGNED));
        app(EventConsumers::class)->run();
    }

    public static function changePrice(Company $company, string $id, int $price, int $version = 2, ?string $signature = self::SIGNED, ?Actor $actor = null, PriceListItemOrigin $origin = PriceListItemOrigin::Manual): Result
    {
        return self::run($company, ChangePriceListItemPrice::direct($id, $version, $price, $origin), $signature, $actor);
    }

    /** Vyřazení položky ve verzi `$version` (potvrzená položka z {@see self::confirmedItem()} má verzi 2). */
    public static function retire(Company $company, string $id, int $version = 2, ?string $signature = self::SIGNED, ?Actor $actor = null): Result
    {
        return self::run($company, RetirePriceListItem::direct($id, $version), $signature, $actor);
    }

    /** Podepsaná úprava potvrzené položky ve verzi `$version` (potvrzená položka z {@see self::confirmedItem()} má verzi 2). */
    public static function edit(Company $company, string $id, string $name = 'Pokládka vinylu', string $unit = 'square_metre', ?string $vatCode = null, ?int $price = null, int $version = 2, ?string $signature = self::SIGNED, ?Actor $actor = null): Result
    {
        return self::run($company, EditConfirmedPriceListItem::direct($id, $version, $name, $unit, $vatCode, $price), $signature, $actor);
    }

    /** Oprava nepotvrzené položky ve verzi `$version` na celou novou podobu. */
    public static function correct(Company $company, string $id, string $name = 'Pokládka vinylu', string $unit = 'square_metre', int $price = 35000, ?string $vatCode = null, int $version = 1, ?Actor $actor = null, PriceListItemOrigin $origin = PriceListItemOrigin::Conversation): Result
    {
        return self::run($company, new CorrectPriceListItem($id, $version, $name, $unit, $price, $vatCode, $origin), actor: $actor);
    }

    /**
     * Řádek tabulky pro zápis mimo akci.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    public static function row(string $companyId, array $overrides = []): array
    {
        return [
            'id' => (string) Str::uuid7(),
            'company_id' => $companyId,
            'name' => 'Vinyl',
            'unit' => 'piece',
            'unit_price' => 100,
            'currency' => 'CZK',
            'state' => 'unconfirmed',
            'origin' => 'manual',
            'created_at' => now(),
            'updated_at' => now(),
            ...$overrides,
        ];
    }

    public static function load(Company $company, string $id): PriceListItem
    {
        return CompanyContext::run($company->id, fn () => PriceListItem::query()->findOrFail($id));
    }

    public static function run(Company $company, Action $action, ?string $signature = null, ?Actor $actor = null, ?string $key = null): Result
    {
        return app(Actions::class)->run($actor ?? Actor::tradesman($company->id, self::member($company)), $action, $key, $signature);
    }
}
