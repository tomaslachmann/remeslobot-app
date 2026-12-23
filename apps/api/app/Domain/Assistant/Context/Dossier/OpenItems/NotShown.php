<?php

namespace App\Domain\Assistant\Context\Dossier\OpenItems;

/**
 * Kolik otevřených věcí do složky patří, ale nevešlo se: počet nese poslední vypsaná položka, protože zdroje
 * {@see OpenItems} jinou cestu k počtu nemají. Když se vešly všechny, pole chybí.
 */
final class NotShown
{
    /**
     * @param  list<array<string, mixed>>  $items  vypsané položky
     * @param  int  $total  kolik jich do složky patří
     * @return list<array<string, mixed>>
     */
    public static function mark(array $items, int $total, string $field): array
    {
        $notShown = $total - count($items);
        if ($items !== [] && $notShown > 0) {
            $items[count($items) - 1][$field] = $notShown;
        }

        return $items;
    }
}
