<?php

namespace App\Domain\PriceList;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\ActiveMembers;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\ConflictException;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Rejection;
use App\Domain\Company\Company;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\Documents\VatRates\VatRateSchedule;
use App\Domain\PriceList\Actions\CorrectPriceListItem;
use App\Domain\Units\Unit;
use App\Support\Database\TransactionLock;
use App\Support\Tenancy\BelongsToCompany;
use App\Support\Time\LocalDate;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Položka ceníku (CONTEXT: Položka ceníku), kořen agregátu; mění se jen akcemi modulu. Cena je
 * v haléřích (ADR 0039) a platí v jednotce položky, kód jednotky nepřevádí. Základ ceny je jeden
 * na firmu (`companies.price_basis`). Kód sazby je kód z `vat_rates`; firma, která DPH neúčtuje,
 * ho nemá.
 *
 * @property string $id
 * @property string $company_id
 * @property string $name
 * @property Unit $unit
 * @property int $unit_price
 * @property string $currency
 * @property string|null $vat_code
 * @property PriceListItemState $state
 * @property PriceListItemOrigin $origin
 * @property int $version
 */
final class PriceListItem extends Model
{
    use BelongsToCompany, HasUuids;

    /** 2^53 − 1: nad tím podepsaná zpráva ani otisk v kanonickém JSON cenu jednoznačně neurčí. */
    public const int MAX_PRICE = 9007199254740991;

    /** Delší název by zbytečně plnil kontext modelu; stejnou mez hlídá CHECK `price_list_items_name_check`. */
    public const int NAME_LIMIT = 200;

    protected $table = 'price_list_items';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'unit' => Unit::class,
            'unit_price' => 'integer',
            'state' => PriceListItemState::class,
            'origin' => PriceListItemOrigin::class,
            'version' => 'integer',
        ];
    }

    /**
     * Položky, ze kterých parťák smí počítat (CONTEXT: Ceník).
     *
     * @return Builder<self>
     */
    public static function confirmed(): Builder
    {
        return self::query()->where('state', PriceListItemState::Confirmed);
    }

    /**
     * Položka pro změnu ceníku pod zámkem řádku. Ceník smí měnit kdokoli ve firmě, s podpisem
     * (zakladatel k #25: „zatim nemame role, vsichni ve firme“); uživatel mimo firmu ne.
     * Role řeší #523.
     *
     * @throws Rejection `not_a_member`
     * @throws ConflictException když položka má jinou verzi
     */
    public static function lockForChange(ActionContext $context, string $id, int $expectedVersion): self
    {
        if (! app(ActiveMembers::class)->isActive((string) $context->actor->id)) {
            throw new Rejection('not_a_member', 'Ceník mění jen člen firmy.');
        }
        $item = LockedAggregate::find(self::class, $id);
        AggregateVersion::expect($item, $expectedVersion);

        return $item;
    }

    /**
     * Název bez okrajových mezer. Kontrola struktury, ne porozumění: aspoň jedno písmeno nebo číslice.
     *
     * @throws Rejection `invalid_name`
     */
    public static function assertName(string $name): string
    {
        $name = trim($name);
        if (preg_match('/[\p{L}\p{N}]/u', $name) !== 1 || mb_strlen($name) > self::NAME_LIMIT) {
            throw new Rejection('invalid_name', 'Položka potřebuje název s písmenem nebo číslicí, nejvýš na '.self::NAME_LIMIT.' znaků.');
        }

        return $name;
    }

    /**
     * Jednotka ze seznamu; jinou kód nepřevádí, řemeslník se upřesní (CONTEXT: Jednotka).
     *
     * @throws Rejection `unit_not_listed` se seznamem jednotek
     */
    public static function assertUnit(string $unit): Unit
    {
        return Unit::tryFrom($unit)
            ?? throw new Rejection('unit_not_listed', 'Tuhle jednotku v seznamu nemám. Kterou ze seznamu myslíš?', ['units' => Unit::values()]);
    }

    /**
     * Název a jednotka jsou ve firmě unikátní mezi nevyřazenými položkami (zakladatel k #25: „Název a jednotka unikátní
     * (Recommended)“; po vyřazení jde stejnou položku přidat znovu, #525). Přesná shoda, žádný výklad jazyka. Zámek na
     * název a jednotku do konce transakce: souběžný duplikát dostane odmítnutí, ne chybu unikátního indexu.
     *
     * @param  string|null  $except  položka, která se opravuje: sama se sebou nekoliduje
     *
     * @throws Rejection `price_list_item_exists` s `item_id` existující položky
     */
    public static function assertUnique(ActionContext $context, string $name, Unit $unit, ?string $except = null): void
    {
        TransactionLock::acquire('price_list_item', "{$context->companyId()}:{$unit->value}:{$name}");
        self::assertFree($name, $unit, $except);
    }

    /**
     * Kontrola unikátu bez zámku pro návrh, který akci teprve založí (karta úpravy): neproveditelný návrh nečeká na
     * souhlas. Souběh rozhodne až {@see self::assertUnique()} v akci.
     *
     * @throws Rejection `price_list_item_exists` s `item_id` existující položky
     */
    public static function assertFree(string $name, Unit $unit, ?string $except = null): void
    {
        $existing = self::query()->where('name', $name)->where('unit', $unit)
            ->where('state', '!=', PriceListItemState::Retired)
            ->when($except !== null, fn (Builder $query) => $query->whereKeyNot($except))
            ->value('id');
        if ($existing !== null) {
            throw new Rejection('price_list_item_exists', 'Tuhle položku se stejnou jednotkou už v ceníku máš.', ['item_id' => $existing]);
        }
    }

    /**
     * Sedí sazba položky k plátcovství firmy? Plátce bez sazby a neplátce se sazbou (po změně plátcovství, #525) cenu
     * zákazníkovi nedají, dokud řemeslník sazbu neopraví; stejné pravidlo jako {@see self::assertVatCode()}.
     */
    public function fitsVatPayer(bool $vatPayer): bool
    {
        return ($this->vat_code !== null) === $vatPayer;
    }

    /**
     * Potvrzené položky, kterým sazba k plátcovství nesedí: totéž pravidlo jako {@see self::fitsVatPayer()} nad dotazem.
     *
     * @return Builder<self>
     */
    public static function confirmedVatMismatch(bool $vatPayer): Builder
    {
        return self::confirmed()->when($vatPayer, fn (Builder $query) => $query->whereNull('vat_code'), fn (Builder $query) => $query->whereNotNull('vat_code'));
    }

    /**
     * Cena od nuly do {@see self::MAX_PRICE}; stejnou mez hlídá CHECK
     * `price_list_items_unit_price_check`.
     */
    public static function isPrice(int $amount): bool
    {
        return $amount >= 0 && $amount <= self::MAX_PRICE;
    }

    /** @throws Rejection `invalid_price`, když cena není {@see self::isPrice()} */
    public static function assertPrice(int $unitPrice): void
    {
        if (! self::isPrice($unitPrice)) {
            throw new Rejection('invalid_price', 'Tahle cena do ceníku nejde.');
        }
    }

    /**
     * Sazbu má jen plátce: `standard` bez sazby a `non_payer` se sazbou `DocumentTotals` nespočítá
     * (#46). Platí pro stav firmy teď, proto i při potvrzení. Sazba musí platit ke dni `$on`, bez něj ke dnešku firmy
     * (doklad ke dni plnění).
     *
     * Položku, kterou po změně plátcovství nejde potvrdit, opraví {@see CorrectPriceListItem}.
     *
     * @throws Rejection `vat_code_required`, `vat_code_not_applicable`, `vat_rate_not_found`
     */
    public static function assertVatCode(?string $vatCode, ?LocalDate $on = null): void
    {
        $company = Company::current();
        if ($company->vat_payer && $vatCode === null) {
            throw new Rejection('vat_code_required', 'Jsi plátce DPH, u položky potřebuju sazbu.');
        }
        if (! $company->vat_payer && $vatCode !== null) {
            throw new Rejection('vat_code_not_applicable', 'Nejsi plátce DPH, položka sazbu nemá.');
        }
        if ($vatCode !== null) {
            VatRateSchedule::fromTable()->rateBp($vatCode, $on ?? $company->today());
        }
    }

    /** Cena v jednotce položky, jak ji čte člověk: „350 Kč/m²“. Jediné místo toho tvaru. */
    public function spokenUnitPrice(): string
    {
        return self::spokenPrice($this->unit_price, $this->currency, $this->unit);
    }

    /** Totéž pro cenu `$price` v haléřích za jednotku `$unit` (cena z dokladu, ne z ceníku). */
    public static function spokenPrice(int $price, string $currency, Unit $unit): string
    {
        return SpokenAmount::of($price, $currency).'/'.$unit->label();
    }

    /**
     * Je řečená jednotka jednotkou téhle položky? Bez řečené jednotky ano. Jiná jednotka je jiná
     * položka (název a jednotka jsou v ceníku unikátní): její cena ani změna ceny to není.
     */
    public function matchesUnit(?string $saidUnit): bool
    {
        return $saidUnit === null || $saidUnit === $this->unit->value;
    }

    /**
     * Jde tuhle položku potvrdit se sazbou `$vatCode`? Stejnou kontrolu dělá akce i návrh „Uložit do ceníku?“,
     * aby neproveditelný návrh nečekal na souhlas.
     *
     * @throws Rejection `item_retired`, `already_confirmed` a odmítnutí {@see self::assertVatCode()}
     */
    public function assertConfirmable(?string $vatCode): void
    {
        $this->assertNotRetired();
        if ($this->state === PriceListItemState::Confirmed) {
            throw new Rejection('already_confirmed', 'Položka už je potvrzená.');
        }
        self::assertVatCode($vatCode);
    }

    /**
     * Jde tuhle položku změnit na `$unitPrice`? Stejnou kontrolu dělá akce i návrh, aby
     * neproveditelný návrh nečekal na souhlas.
     *
     * @throws Rejection `item_retired`, `invalid_price`, `price_unchanged`
     */
    public function assertPriceChange(int $unitPrice): void
    {
        $this->assertNotRetired();
        self::assertPrice($unitPrice);
        if ($this->unit_price === $unitPrice) {
            throw new Rejection('price_unchanged', 'Tuhle cenu položka už má.');
        }
    }

    /**
     * Jde tuhle položku opravit? Jen nepotvrzenou: potvrzená se mění s podpisem (změna ceny, úprava, vyřazení; #525).
     *
     * @throws Rejection `item_retired`, `already_confirmed`
     */
    public function assertCorrectable(): void
    {
        $this->assertNotRetired();
        if ($this->state === PriceListItemState::Confirmed) {
            throw new Rejection('already_confirmed', 'Položka už je potvrzená, takhle opravit nejde. Uprav ji jako potvrzenou položku.');
        }
    }

    /**
     * Cena v jednotce a její původ, jediné místo, kde se existující položce mění: původ patří k ceně, takže s novou cenou
     * nebo jednotkou ho určí ten, kdo je přinesl (`$origin`); beze změny obou zůstává dosavadní.
     */
    public function price(Unit $unit, int $unitPrice, PriceListItemOrigin $origin): void
    {
        if ($unit !== $this->unit || $unitPrice !== $this->unit_price) {
            $this->origin = $origin;
        }
        $this->unit = $unit;
        $this->unit_price = $unitPrice;
    }

    /**
     * Vyřazená položka se už nemění: zůstává jen kvůli historii a dokladům, které na ni odkazují (#525).
     *
     * @throws Rejection `item_retired`
     */
    public function assertNotRetired(): void
    {
        if ($this->state === PriceListItemState::Retired) {
            throw new Rejection('item_retired', 'Položka je z ceníku vyřazená.');
        }
    }
}
