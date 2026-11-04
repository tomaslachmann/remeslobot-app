<?php

namespace App\Domain\Crystallization\Rows;

use App\Domain\Crystallization\Block;

/**
 * Klíč slotu v řádku bloku (ADR 0042, M2). Řádky jsou obecné pro všechny druhy vět, takže
 * tvar klíče zná jen jádro; klíč je strukturovaný identifikátor, ne přirozený jazyk.
 *
 * - `rows[<row_id>].<pole>`: řádek, který blok zná; `row_id` přiděluje kód ({@see Block}).
 * - `new_rows[<tmp_id>].<pole>`: řádek, který vzniká v tomtéž okně (`new_rows`); `tmp_id`
 *   dal model a jádro ho v okně přeloží na přidělený `row_id` ({@see WindowRows}).
 */
final class RowSlot
{
    private const string ROW_PREFIX = 'rows[';

    private const string NEW_ROW_PREFIX = 'new_rows[';

    private const string SEPARATOR = '].';

    public static function key(string $rowId, string $field): string
    {
        return self::ROW_PREFIX.$rowId.self::SEPARATOR.$field;
    }

    public static function newRowKey(string $tmpId, string $field): string
    {
        return self::NEW_ROW_PREFIX.$tmpId.self::SEPARATOR.$field;
    }

    /**
     * `row_id` řádku, do kterého slot patří; `null` u slotu mimo řádky. Poškozený klíč
     * řádku (bez `row_id` nebo pole) vrátí prázdný `row_id`, který žádný řádek nemá.
     */
    public static function rowId(string $key): ?string
    {
        return self::parse(self::ROW_PREFIX, $key)[0] ?? null;
    }

    /**
     * `tmp_id` nového řádku z téhož okna; `null` u klíče, který na nový řádek neodkazuje.
     * Poškozený klíč (bez `tmp_id` nebo pole) vrátí prázdný `tmp_id`, který jádro nepřeloží.
     */
    public static function tmpId(string $key): ?string
    {
        return self::parse(self::NEW_ROW_PREFIX, $key)[0] ?? null;
    }

    /**
     * Pole řádku, do kterého slot patří (`rows[r1].quantity` → `quantity`, stejně u `new_rows`);
     * `null` u slotu mimo řádky. Poškozený klíč řádku vrátí prázdné pole, které žádný druh věty nemá.
     */
    public static function field(string $key): ?string
    {
        return (self::parse(self::ROW_PREFIX, $key) ?? self::parse(self::NEW_ROW_PREFIX, $key))[1] ?? null;
    }

    /** Klíč téhož pole jako `$newRowKey`, ale v řádku s přiděleným `$rowId`. */
    public static function inRow(string $newRowKey, string $rowId): string
    {
        return self::key($rowId, self::parse(self::NEW_ROW_PREFIX, $newRowKey)[1] ?? '');
    }

    /**
     * `[id, pole]` klíče s předponou; `null` bez předpony, `['', '']` u poškozeného klíče.
     *
     * @return array{string, string}|null
     */
    private static function parse(string $prefix, string $key): ?array
    {
        if (! str_starts_with($key, $prefix)) {
            return null;
        }

        $start = strlen($prefix);
        $end = strpos($key, self::SEPARATOR, $start);
        $field = $end === false ? '' : substr($key, $end + strlen(self::SEPARATOR));

        return $field === '' ? ['', ''] : [substr($key, $start, (int) $end - $start), $field];
    }
}
