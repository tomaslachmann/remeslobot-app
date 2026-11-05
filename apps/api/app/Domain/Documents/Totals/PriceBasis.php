<?php

namespace App\Domain\Documents\Totals;

/**
 * Co znamenají ceny položek (CONTEXT: Základ ceny): bez DPH (výpočet zdola), nebo s DPH (výpočet
 * shora podle § 37 ZDPH). Uzavřená zákonná dvojice se stejným vzorcem a jiným jmenovatelem, proto
 * výčet, ne modul v registru.
 */
enum PriceBasis: string
{
    /** Basis pointů v celku: 2100 = 21 %. */
    private const int WHOLE_BP = 10000;

    case Net = 'net';
    case Gross = 'gross';

    /** DPH ze součtu položek skupiny, half-up od nuly. */
    public function vat(int $amount, int $rateBp): int
    {
        return ExactAmount::mulDiv($amount, $rateBp, match ($this) {
            self::Net => self::WHOLE_BP,
            self::Gross => self::WHOLE_BP + $rateBp,
        });
    }

    /** Základ daně skupiny. Shora se dopočítá, aby základ + DPH dalo přesně součet položek. */
    public function base(int $amount, int $vat): int
    {
        return match ($this) {
            self::Net => $amount,
            self::Gross => ExactAmount::subtract($amount, $vat),
        };
    }
}
