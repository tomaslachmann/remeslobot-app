<?php

namespace App\Domain\Crystallization\Rows;

use App\Domain\Crystallization\Block;

/**
 * Klíč slotu v řádku bloku: `rows[<row_id>].<pole>` (ADR 0042, M2). Řádky jsou obecné pro
 * všechny druhy vět, takže tvar klíče zná jen jádro; `row_id` přiděluje kód ({@see Block}).
 * Klíč je strukturovaný identifikátor, ne přirozený jazyk.
 */
final class RowSlot
{
    private const string PREFIX = 'rows[';

    private const string SEPARATOR = '].';

    public static function key(string $rowId, string $field): string
    {
        return self::PREFIX.$rowId.self::SEPARATOR.$field;
    }

    /**
     * `row_id` řádku, do kterého slot patří; `null` u slotu mimo řádky. Poškozený klíč
     * řádku (bez `row_id` nebo pole) vrátí prázdný `row_id`, který žádný řádek nemá.
     */
    public static function rowId(string $key): ?string
    {
        if (! str_starts_with($key, self::PREFIX)) {
            return null;
        }

        $end = strpos($key, self::SEPARATOR, strlen(self::PREFIX));

        return $end === false ? '' : substr($key, strlen(self::PREFIX), $end - strlen(self::PREFIX));
    }
}
