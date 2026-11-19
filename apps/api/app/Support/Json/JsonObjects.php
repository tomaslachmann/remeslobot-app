<?php

namespace App\Support\Json;

use Illuminate\Support\Str;

/**
 * Seznamy objektů z dat, jak je poslal model nebo uložila karta (třeba tvrzení odpovědi `reply_customer`).
 * Sdílí je parťák i odchozí zprávy, aby každý nečetl tvar po svém (#793).
 */
final class JsonObjects
{
    /**
     * Seznam objektů: co není objekt, je prázdný objekt, aby pořadí (čísla `{claim:n}`) zůstalo; co není pole,
     * je prázdný seznam.
     *
     * @return list<array<string, mixed>>
     */
    public static function listed(mixed $items): array
    {
        /** @var list<array<string, mixed>> */
        return is_array($items) ? array_values(array_map(fn (mixed $item): array => is_array($item) ? $item : [], $items)) : [];
    }

    /**
     * Objekty s UUID v hodnotách nejvyšší úrovně malými písmeny: uložená data pak jde hledat přesnou shodou
     * (`@>`), i když UUID přišlo velkými. UUID je strukturovaný identifikátor, jiné hodnoty se nemění.
     *
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    public static function canonicalUuids(array $items): array
    {
        return array_map(fn (array $item): array => array_map(fn (mixed $value): mixed => is_string($value) && Str::isUuid($value) ? Str::lower($value) : $value, $item), $items);
    }
}
