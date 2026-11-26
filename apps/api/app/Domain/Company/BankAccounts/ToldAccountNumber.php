<?php

namespace App\Domain\Company\BankAccounts;

use App\Domain\Actions\Rejection;

/**
 * Účet, jak ho řekl řemeslník (#1557): české číslo účtu, nebo český IBAN (orchestrátor 26. 11. 2026, review #1654).
 * Z IBAN se vezme kód banky, předčíslí a číslo a ověří se jako české číslo, takže karta ukáže obojí jako u čísla.
 * IBAN jiné země se odmítne: QR platba je tuzemský formát a účet firmy je český ({@see Iban}). Strukturovaný
 * identifikátor, ne přirozený jazyk (CLAUDE.md, ADR 0041).
 */
final readonly class ToldAccountNumber
{
    public const string FOREIGN = 'foreign_account';

    /** IBAN v elektronickém i tištěném tvaru: dvě písmena země, dvě kontrolní číslice a zbytek. */
    private const string IBAN_SHAPE = '/\A[A-Z]{2}[0-9]{2}[A-Z0-9]+\z/';

    /** @throws Rejection `invalid_account_number`, `invalid_iban`, `foreign_account` */
    public static function parse(string $value): CzechAccountNumber
    {
        $compact = strtoupper((string) preg_replace('/\s+/u', '', $value));
        if (preg_match(self::IBAN_SHAPE, $compact) !== 1) {
            return CzechAccountNumber::parse($value);
        }
        if (! str_starts_with($compact, 'CZ')) {
            throw new Rejection(self::FOREIGN, 'Účet v jiné zemi přidat nejde, jen český účet: číslo/kód banky nebo IBAN začínající CZ.');
        }
        $bban = substr(Iban::parse($compact)->value, 4);

        return CzechAccountNumber::parse(substr($bban, 4, 6).'-'.substr($bban, 10).'/'.substr($bban, 0, 4));
    }
}
