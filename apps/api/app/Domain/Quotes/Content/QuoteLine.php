<?php

namespace App\Domain\Quotes\Content;

use App\Domain\Actions\Rejection;
use App\Domain\Documents\Totals\LineItem;
use App\Domain\Documents\VatModes\VatModes;
use App\Domain\Units\Unit;
use InvalidArgumentException;

/** Vstup položky. Původ je metadata bez odlišného chování, nikoli varianta výpočtu. */
final readonly class QuoteLine
{
    /** Odkud je položka; stejné hodnoty hlídá CHECK `quote_lines_origin_check`. */
    public const array ORIGINS = ['price_list', 'measurement', 'said'];

    /** Nejdelší název položky; stejnou mez hlídá CHECK `quote_lines_name_check`. */
    public const int NAME_LIMIT = 500;

    public function __construct(
        public string $name,
        public string $quantity,
        public Unit $unit,
        public int $unitPrice,
        public string $vatMode,
        public ?string $vatCode,
        public string $origin,
    ) {}

    /** @throws Rejection */
    public function forTotals(): LineItem
    {
        if (trim($this->name) === '' || mb_strlen($this->name) > self::NAME_LIMIT || ! in_array($this->origin, self::ORIGINS, true)) {
            throw new Rejection('invalid_quote_line', 'Položka potřebuje název do 500 znaků a známý původ.');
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
