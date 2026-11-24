<?php

namespace App\Domain\Documents\Snapshot;

use Locale;

/**
 * Český název státu z kódu ISO 3166 v adrese snímku (strukturovaný identifikátor) z dat ICU v PHP (`intl`).
 * Jediné místo pro ISDOC i tištěný doklad, takže se název státu nerozejde.
 */
final class CountryName
{
    /** Název státu česky („Česko“); prázdný kód dá prázdný název. */
    public static function of(string $code): string
    {
        return $code === '' ? '' : (string) Locale::getDisplayRegion('und-'.$code, 'cs');
    }
}
