<?php

namespace App\Domain\Assistant\Tools;

use App\Domain\Drawer\Records\RecordAddress;

/**
 * Adresy záznamů, jejichž data výsledek nástroje nese vložená (zákazník, návštěvy a dohody ve čtení zakázky, #1717):
 * stojí v datech výsledku pod klíčem `address`. Text pod tím klíčem, který adresou záznamu není, se přeskočí.
 * Podle nich paměť nástrojů pozná, že snímek zastaral ({@see ToolOutcome::watching()}).
 */
final class WatchedAddresses
{
    /**
     * @param  array<array-key, mixed>  $data
     * @return list<RecordAddress>
     */
    public static function in(array $data): array
    {
        $found = [];
        array_walk_recursive($data, function (mixed $value, int|string $key) use (&$found): void {
            $parts = $key === 'address' && is_string($value) ? explode('/', trim($value)) : [];
            $found = count($parts) === 2 && RecordAddress::idOf(implode('/', $parts)) !== null ? [...$found, new RecordAddress($parts[0], $parts[1])] : $found;
        });

        return $found;
    }
}
