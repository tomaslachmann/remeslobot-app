<?php

namespace App\Domain\Crystallization\Values\Price;

/**
 * Co řemeslník zvolil u řečené ceny položky ceníku, která se od ceníku liší (návrh §3.4): pole
 * `origin` ceny v bloku. Nastaví ho jen kód jako možnost otázky „Kterou cenu?“; model ani volná
 * odpověď ho nepošlou, protože striktní schéma ceny ({@see PriceValue}) jiná pole nepustí. Cena
 * bez pole je, jak ji řekl model.
 *
 * Stejnými hodnotami označuje cenu řádku i náhled faktury (`Dictation\Preview\PricedLine`, #1162): `price_list`, nebo
 * `said`. Tam to není volba řemeslníka ani pole v bloku: řečenou cenu jinou než ceník bere faktura bez otázky a jen
 * to ve výstupu náhledu řekne.
 */
enum PriceOrigin: string
{
    /** Platí cena ceníku. */
    case PriceList = 'price_list';

    /** Řečená cena jednorázově, jen pro tenhle řádek; ceník zůstane. */
    case Said = 'said';

    /** Řečená cena jako návrh „Změň ceník“ ke schválení. */
    case PriceListChange = 'price_list_change';

    /** Pole ceny v bloku. */
    public const string FIELD = 'origin';

    /**
     * Volba u ceny `$price` (`SlotValue::$data`); `null`, když cena volbu nemá.
     *
     * @param  array<string, mixed>|null  $price
     */
    public static function of(?array $price): ?self
    {
        $origin = $price[self::FIELD] ?? null;

        return is_string($origin) ? self::tryFrom($origin) : null;
    }
}
