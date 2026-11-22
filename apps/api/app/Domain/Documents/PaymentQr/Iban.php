<?php

namespace App\Domain\Documents\PaymentQr;

use App\Domain\Company\BankAccounts\CzechAccountNumber;

/**
 * IBAN (ISO 13616) v elektronickém tvaru: tvar podle země z {@see self::FORMATS} a zbytek modulo 97 roven 1.
 * Strukturovaný identifikátor, ne přirozený jazyk (CLAUDE.md, ADR 0041): kontrola jen převede tištěný zápis
 * po čtveřicích na jeden tvar, nic nehádá.
 *
 * Délku a znaky hlídá tvar země, ne modulo 97: IBAN s dopočtenými kontrolními číslicemi (třeba z českého čísla
 * účtu) má zbytek 1 vždy, i když by se v něm číslo doplnilo špatně. Z českého čísla účtu ho skládá
 * {@see CzechAccountNumber}.
 *
 * TODO(#271): přesunout k účtům firmy (`Company\BankAccounts`), QR platba IBAN jen spotřebovává. Dnes vzniká cyklus
 * Company → Documents (`Iban`) a Documents → Company (`Parties`); přesun se nevešel do stropu souborů části 2.
 */
final readonly class Iban
{
    /**
     * Tvar celého IBAN podle kódu země. Zatím jen české účty: QR platba (SPAYD) je formát tuzemského platebního
     * styku a účet firmy řemeslník zadává českým číslem (rozhodnutí zakladatele 22. 11. 2026 v #271). Jiná země je
     * odmítnutí, dokud ji sem někdo nepřidá.
     */
    private const array FORMATS = ['CZ' => '/\ACZ[0-9]{22}\z/'];

    private function __construct(public string $value) {}

    /**
     * Mezery z tištěného zápisu („CZ65 0800 …“) se vynechají a písmena převedou na velká.
     *
     * @throws InvalidIban země mimo {@see self::FORMATS}, jiná délka nebo znaky, nebo nesedí kontrolní číslice
     */
    public static function parse(string $value): self
    {
        $iban = strtoupper((string) preg_replace('/\s+/u', '', $value));
        $format = self::FORMATS[substr($iban, 0, 2)] ?? null;
        if ($format === null || preg_match($format, $iban) !== 1 || self::remainder($iban) !== 1) {
            throw InvalidIban::create();
        }

        return new self($iban);
    }

    /**
     * IBAN z kódu země a národního čísla účtu (BBAN): kontrolní číslice dopočítá jako 98 minus zbytek modulo 97
     * s nulami místo nich. Výsledek ještě projde {@see parse()}, takže délku a znaky hlídá tvar země.
     *
     * @throws InvalidIban země mimo {@see self::FORMATS} nebo BBAN jiného tvaru
     */
    public static function compose(string $country, string $bban): self
    {
        return self::parse($country.sprintf('%02d', 98 - self::remainder($country.'00'.$bban)).$bban);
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
