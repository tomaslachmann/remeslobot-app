<?php

namespace App\Domain\Quotes\Content;

use App\Domain\Actions\Rejection;
use App\Domain\Documents\Totals\LineItem;
use App\Domain\Documents\VatModes\VatModes;
use App\Domain\Units\Unit;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Vstup položky. Původ je metadata bez odlišného chování, nikoli varianta výpočtu. Položka z ceníku smí nést
 * ID položky ceníku (#1295), ze kterého se počítá, v kolika odeslaných nabídkách položka ceníku je.
 */
final readonly class QuoteLine
{
    /** Odkud je položka; stejné hodnoty hlídá CHECK `quote_lines_origin_check`. */
    public const array ORIGINS = [self::FROM_PRICE_LIST, 'measurement', 'said'];

    /** Nejdelší název položky; stejnou mez hlídá CHECK `quote_lines_name_check`. */
    public const int NAME_LIMIT = 500;

    /** Původ, u kterého smí být ID položky ceníku; totéž hlídá CHECK `quote_lines_price_list_item_check`. */
    public const string FROM_PRICE_LIST = 'price_list';

    public function __construct(
        public string $name,
        public string $quantity,
        public Unit $unit,
        public int $unitPrice,
        public string $vatMode,
        public ?string $vatCode,
        public string $origin,
        public ?string $priceListItemId = null,
    ) {}

    /**
     * Má položka název do {@see self::NAME_LIMIT} znaků a známý původ? Jediná kontrola pro položku nabídky i položku
     * konceptu dokladu (`DraftLine`); stejné meze hlídají CHECKy `quote_lines` i `document_lines`.
     */
    public static function describes(string $name, string $origin): bool
    {
        return trim($name) !== '' && mb_strlen($name) <= self::NAME_LIMIT && in_array($origin, self::ORIGINS, true);
    }

    /** @throws Rejection */
    public function forTotals(): LineItem
    {
        if (! self::describes($this->name, $this->origin)) {
            throw new Rejection('invalid_quote_line', 'Položka potřebuje název do 500 znaků a známý původ.');
        }
        if ($this->priceListItemId !== null && ($this->origin !== self::FROM_PRICE_LIST || ! Str::isUuid($this->priceListItemId))) {
            throw new Rejection('invalid_quote_line', 'Položku ceníku jde uvést jen u položky s původem z ceníku.');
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
