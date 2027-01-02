<?php

namespace App\Domain\Quotes\Content;

use App\Domain\Actions\Rejection;
use App\Domain\Documents\Totals\LineItem;
use App\Domain\Documents\VatModes\VatModes;
use App\Domain\Quotes\Discount\AppliedDiscount;
use App\Domain\Units\Unit;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Vstup položky. Původ je metadata bez odlišného chování, nikoli varianta výpočtu. Položka z ceníku nebo s řečenou
 * cenou smí nést ID položky ceníku (#1295, #1224), ze kterého se počítá, v kolika odeslaných nabídkách položka ceníku
 * je. Sazba je odhad (`$vatEstimated`) jako u položky konceptu faktury (#1528): takovou verzi `SendQuote` neodešle.
 * Klíč řádku (`$key`, `quote_lines.line_key`) je číslo položky stálé v celé nabídce: položka si ho nese mezi verzemi,
 * i když změní název, cenu nebo místo, a smazané číslo se znovu nepoužije; položka bez klíče je nová a číslo jí přidělí
 * zápis verze (`QuoteRevision::write()`). Drží se jím sleva na položku (#2444).
 * Řádek slevy ({@see self::discount()}) položka není: tvoří ho jen kód (`DiscountLines`), volající ho v položkách poslat
 * nesmí a {@see self::forTotals()} ho odmítne.
 * Položku z věty řemeslníka sestaví a ocení koncept faktury (`DraftLine::quoteLine()`), druhý převod nabídka nemá.
 */
final readonly class QuoteLine
{
    /** Odkud je položka; stejné hodnoty hlídá CHECK `quote_lines_origin_check`. */
    public const array ORIGINS = [self::FROM_PRICE_LIST, 'measurement', 'said'];

    /** Nejdelší název položky; stejnou mez hlídá CHECK `quote_lines_name_check`. */
    public const int NAME_LIMIT = 500;

    /** Původ položky z ceníku. */
    public const string FROM_PRICE_LIST = 'price_list';

    /**
     * Původy, u kterých smí být ID položky ceníku: z ceníku, nebo řečená cena u položky ceníku (#1224). Totéž hlídají
     * CHECKy `quote_lines_price_list_item_check` a `document_lines_price_list_item_check`.
     */
    public const array LISTED_ORIGINS = [self::FROM_PRICE_LIST, 'said'];

    /** Původ řádku slevy; stejnou hodnotu dovoluje CHECK `quote_lines_origin_check`, mezi původy položek není. */
    public const string DISCOUNT = 'discount';

    public function __construct(
        public string $name,
        public string $quantity,
        public Unit $unit,
        public int $unitPrice,
        public string $vatMode,
        public ?string $vatCode,
        public string $origin,
        public ?string $priceListItemId = null,
        public bool $vatEstimated = false,
        public ?int $key = null,
        public ?int $discountedKey = null,
        public ?int $discountNo = null,
        public ?int $discountGiven = null,
        public ?string $discountShare = null,
    ) {}

    /** Táž položka s klíčem řádku `$key`. */
    public function withKey(?int $key): self
    {
        return new self($this->name, $this->quantity, $this->unit, $this->unitPrice, $this->vatMode, $this->vatCode, $this->origin, $this->priceListItemId, $this->vatEstimated, $key);
    }

    /** Táž položka zařazená do dílu slevy `$share` ({@see AppliedDiscount::shareOf()}). */
    public function inShare(?string $share): self
    {
        return new self($this->name, $this->quantity, $this->unit, $this->unitPrice, $this->vatMode, $this->vatCode, $this->origin, $this->priceListItemId, $this->vatEstimated, $this->key, discountShare: $share);
    }

    /**
     * Řádek slevy `$name` se zápornou částkou `$amount` v režimu a sazbě položek, ze kterých se odečítá; `$discountedKey` je
     * klíč položky, na kterou sleva je (`null` = z celé nabídky), `$no` pořadí slevy mezi slevami dokladu (od 1) a `$given` kolik z ní
     * řádek dává v tom, v čem se sleva počítá (sleva 500 Kč s DPH je na řádku bez DPH 413,22 Kč, ale dává 500). `$share` je
     * díl, ze kterého řádek je, u slevy na položku díl té položky.
     */
    public static function discount(string $name, int $amount, string $vatMode, ?string $vatCode, ?int $discountedKey, int $no, int $given, ?string $share = null): self
    {
        return new self($name, '1.000', Unit::LumpSum, $amount, $vatMode, $vatCode, self::DISCOUNT, discountedKey: $discountedKey, discountNo: $no, discountGiven: $given, discountShare: $share);
    }

    /**
     * Má položka název do {@see self::NAME_LIMIT} znaků a známý původ? Jediná kontrola pro položku nabídky i položku
     * konceptu dokladu (`DraftLine`); stejné meze hlídají CHECKy `quote_lines` i `document_lines`.
     */
    public static function describes(string $name, string $origin): bool
    {
        return trim($name) !== '' && mb_strlen($name) <= self::NAME_LIMIT && in_array($origin, self::ORIGINS, true);
    }

    /**
     * Co je špatně na odkazu do ceníku a odhadu sazby položky, nebo `null`, když nic. Jediná kontrola pro položku
     * nabídky i položku konceptu dokladu (`DraftLine`), kód odmítnutí si dá každá sama: položka ceníku jen u původu
     * z {@see self::LISTED_ORIGINS} a jen jako UUID, odhadnout jde jen sazbu, kterou položka má.
     */
    public static function referenceProblem(string $origin, ?string $priceListItemId, ?string $vatCode, bool $vatEstimated): ?string
    {
        if ($priceListItemId !== null && (! in_array($origin, self::LISTED_ORIGINS, true) || ! Str::isUuid($priceListItemId))) {
            return 'Položku ceníku jde uvést jen u položky z ceníku nebo s řečenou cenou.';
        }

        return $vatEstimated && $vatCode === null ? 'Odhadnout jde jen sazbu, kterou položka má.' : null;
    }

    /** @throws Rejection */
    public function forTotals(): LineItem
    {
        if (! self::describes($this->name, $this->origin)) {
            throw new Rejection('invalid_quote_line', 'Položka potřebuje název do 500 znaků a známý původ.');
        }
        $problem = self::referenceProblem($this->origin, $this->priceListItemId, $this->vatCode, $this->vatEstimated);
        if ($problem !== null) {
            throw new Rejection('invalid_quote_line', $problem);
        }
        if (VatModes::registered()->find($this->vatMode) === null) {
            throw new Rejection('invalid_vat_mode', 'Neznámý režim DPH položky nabídky.');
        }
        try {
            return new LineItem($this->quantity, $this->unitPrice, $this->vatMode, $this->vatCode);
        } catch (InvalidArgumentException) {
            throw new Rejection('invalid_quantity', 'Množství musí být desetinný řetězec s nejvýše třemi desetinnými místy.');
        }
    }
}
