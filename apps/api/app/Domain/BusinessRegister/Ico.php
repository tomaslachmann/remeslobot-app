<?php

namespace App\Domain\BusinessRegister;

/**
 * IČO (CONTEXT: IČO): osm číslic, poslední je kontrolní (modulo 11). Strukturovaný identifikátor,
 * ne přirozený jazyk (CLAUDE.md, ADR 0041): kontrola jen převede zápis na jeden tvar, nic nehádá.
 */
final readonly class Ico
{
    private function __construct(public string $value) {}

    /**
     * Mezery ve skupinách („088 12 345“) se vynechají, kratší starší zápis se doplní nulami zleva
     * na osm číslic, jak IČO vede ARES.
     *
     * @throws InvalidIco hodnota nemá tvar IČO nebo nesedí kontrolní číslice
     */
    public static function parse(string $value): self
    {
        $digits = (string) preg_replace('/\s+/u', '', $value);
        if ($digits === '' || strlen($digits) > 8 || ! ctype_digit($digits)) {
            throw InvalidIco::create();
        }
        $digits = str_pad($digits, 8, '0', STR_PAD_LEFT);
        if ((int) $digits[7] !== self::checkDigit($digits)) {
            throw InvalidIco::create();
        }

        return new self($digits);
    }

    /** Váhy 8 až 2 na prvních sedm číslic; zbytek 0 dává 1, zbytek 1 dává 0. */
    private static function checkDigit(string $digits): int
    {
        $sum = 0;
        for ($i = 0; $i < 7; $i++) {
            $sum += (int) $digits[$i] * (8 - $i);
        }

        return (11 - $sum % 11) % 10;
    }
}
