<?php

namespace App\Domain\Units\Quantity;

use App\Domain\Units\Unit;
use InvalidArgumentException;

/**
 * Množství jako text, jediné místo jeho přesnosti a ořezu nul: tři desetinná místa jako sloupec
 * `numeric(12,3)`, nuly na konci pryč. Strojový tvar s tečkou jde do výpočtu ({@see decimal()}),
 * lidský s čárkou a mezerou mezi tisíci do věty ({@see spoken()}), s jednotkou {@see withUnit()}.
 */
final readonly class Quantity
{
    private const int DECIMALS = 3;

    public function __construct(private int|float $value) {}

    /**
     * Množství z desetinného řetězce sloupce `numeric(12,3)` („12.500“). Modul dokladů desetinná čísla nezná
     * (ADR 0039), převod je proto tady (#1449).
     *
     * @throws InvalidArgumentException když řetězec není číslo
     */
    public static function fromDecimal(string $decimal): self
    {
        return is_numeric($decimal) ? new self((float) $decimal) : throw new InvalidArgumentException('Množství není číslo.');
    }

    /** Desetinný řetězec pro výpočet („4.5“, „1000.5“). */
    public function decimal(): string
    {
        return $this->formatted('.', '');
    }

    /** Text pro člověka („4,5“, „1 000,5“). */
    public function spoken(): string
    {
        return $this->formatted(',', ' ');
    }

    /**
     * Množství s označením jednotky, jak ho čte zákazník („12,5 m²“, „1 paušál“): jediný zápis pro portál nabídky
     * i položky faktury ve zprávě (#292). Bez jednotky jen číslo.
     */
    public function withUnit(?Unit $unit): string
    {
        return $unit === null ? $this->spoken() : $this->spoken().' '.$unit->label();
    }

    private function formatted(string $point, string $thousands): string
    {
        return rtrim(rtrim(number_format((float) $this->value, self::DECIMALS, $point, $thousands), '0'), $point);
    }
}
