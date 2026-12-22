<?php

namespace App\Domain\People\Identifiers;

use Illuminate\Support\Facades\Config;

/**
 * Otisk adresy ve firmě pro záznam, který má přežít výmaz člověka a adresu nesmí prozradit ({@see IdentifierComplaint},
 * ADR 0040). Jediný výpočet: zápis i hledání musí počítat stejně, jinak blokace potichu mine.
 *
 * HMAC klíčem aplikace, ne holý hash: adresy a čísla jdou uhodnout ze seznamu, bez klíče by je z databáze šlo zjistit.
 * Firma je v otisku, aby stejná adresa měla v každé firmě jiný a firmy nešlo podle otisků párovat. Výměna `APP_KEY`
 * by dřívější otisky přestala poznávat.
 */
final class IdentifierFingerprint
{
    /** @param  string  $value  hodnota normalizovaná registrem {@see IdentifierTypes} */
    public static function of(string $companyId, string $type, string $value): string
    {
        return hash_hmac('sha256', 'identifier:v1:'.strtolower($companyId).":{$type}:{$value}", Config::string('app.key'));
    }
}
