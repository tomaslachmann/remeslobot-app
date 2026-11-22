<?php

namespace App\Domain\Documents\PaymentQr;

/**
 * IBAN (ISO 13616) v elektronickém tvaru: kód země, dvě kontrolní číslice a 11 až 30 písmen či číslic, celkem
 * nejvýš 34 znaků, a zbytek modulo 97 roven 1. Strukturovaný identifikátor, ne přirozený jazyk (CLAUDE.md,
 * ADR 0041): kontrola jen převede tištěný zápis po čtveřicích na jeden tvar, nic nehádá. Délku podle země
 * neověřuje; špatnou délku s nesedící kontrolou modulo 97 odmítne stejně. Z českého čísla účtu ho skládá
 * {@see \App\Domain\Company\BankAccounts\CzechAccountNumber}.
 */
final readonly class Iban
{
    private function __construct(public string $value) {}

    /**
     * Mezery z tištěného zápisu („CZ58 5500 …“) se vynechají a písmena převedou na velká.
     *
     * @throws InvalidIban hodnota nemá tvar IBAN nebo nesedí kontrolní číslice
     */
    public static function parse(string $value): self
    {
        $iban = strtoupper((string) preg_replace('/\s+/u', '', $value));
        if (preg_match('/\A[A-Z]{2}[0-9]{2}[A-Z0-9]{11,30}\z/', $iban) !== 1 || self::remainder($iban) !== 1) {
            throw InvalidIban::create();
        }

        return new self($iban);
    }

    /**
     * IBAN z kódu země a národního čísla účtu (BBAN): kontrolní číslice dopočítá jako 98 minus zbytek modulo 97
     * s nulami místo nich. Výsledek ještě projde {@see parse()}, takže tvar hlídá jedno místo.
     *
     * @throws InvalidIban kód země nebo BBAN nemá tvar IBAN
     */
    public static function compose(string $country, string $bban): self
    {
        $check = 98 - self::remainder($country.'00'.$bban);

        return self::parse($country.sprintf('%02d', $check).$bban);
    }

    /**
     * Zbytek modulo 97 po přesunu prvních čtyř znaků na konec a převodu písmen na čísla (A = 10 … Z = 35).
     * Počítá se po číslicích, aby se číslo nemuselo vejít do `int`.
     */
    private static function remainder(string $iban): int
    {
        $remainder = 0;
        foreach (str_split(substr($iban, 4).substr($iban, 0, 4)) as $char) {
            $digits = ctype_digit($char) ? $char : (string) (ord($char) - ord('A') + 10);
            foreach (str_split($digits) as $digit) {
                $remainder = ($remainder * 10 + (int) $digit) % 97;
            }
        }

        return $remainder;
    }
}
