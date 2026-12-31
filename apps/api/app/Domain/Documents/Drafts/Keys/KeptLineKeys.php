<?php

namespace App\Domain\Documents\Drafts\Keys;

use App\Domain\Documents\Actions\ReviseInvoiceDraft;
use App\Domain\Documents\Drafts\DraftLine;

/**
 * Klíč řádku položky, která v konceptu faktury už je, drží server, ne volající (#2563): úprava větou i na kartě posílá
 * úplný seznam položek bez klíčů a sleva na položku se drží klíčem. Úprava konceptu ({@see ReviseInvoiceDraft}) proto
 * položce bez klíče převezme klíč uložené položky téže identity; klíč ve vstupu nese jen položka převzatá z nabídky.
 *
 * Identita položky, jen přesnou shodou, v tomhle pořadí (kromě poslední jedna k jedné):
 * 1. položka shodná ve všech polích na stejném místě;
 * 2. položka shodná ve všech polích jinde (posunutá);
 * 3. položka na stejném místě se stejným názvem (změnila se cena, množství, jednotka nebo sazba);
 * 4. položka s názvem, který má mezi zbylými uloženými i mezi zbylými poslanými jen jedna (posunutá a změněná).
 * 5. položka rozdělená na víc řádků: poslané řádky, které se od uložené liší jen množstvím a dohromady ho mají nejvýš
 *    stejné, dostanou její klíč všechny, takže sleva na položku platí na všechny ({@see self::split()}).
 * Klíč, který nejde přiřadit jednoznačně, se na cizí položku nepřilepí: zmizí a sleva na tu položku s ním, což se
 * volající dozví z výsledku úpravy. Text položek se nevykládá, jen porovnává na rovnost.
 */
final class KeptLineKeys
{
    /**
     * Položky `$lines` s klíči převzatými z uložených položek `$stored`.
     *
     * @param  list<DraftLine>  $stored  položky konceptu před úpravou
     * @param  list<DraftLine>  $lines  úplný seznam z úpravy
     * @return list<DraftLine>
     */
    public static function onto(array $stored, array $lines): array
    {
        $given = array_filter(array_map(fn (DraftLine $line): ?int => $line->key, $lines), is_int(...));
        // Uložená položka bez klíče klíč nepředává, ale svou poslanou položku si vezme: jinak by na ni padl klíč jiné.
        $kept = array_filter($stored, fn (DraftLine $line): bool => ! in_array($line->key, $given, true));
        $free = array_filter($lines, fn (DraftLine $line): bool => $line->key === null);
        $assign = function (int $from, ?int $to) use (&$kept, &$free, &$lines): void {
            if ($to !== null) {
                $lines[$to] = $lines[$to]->withKey($kept[$from]->key);
                unset($kept[$from], $free[$to]);
            }
        };

        foreach ($kept as $at => $old) {
            $assign($at, isset($free[$at]) && $free[$at]->changedFields($old) === [] ? $at : null);
        }
        foreach ($kept as $at => $old) {
            $assign($at, array_find_key($free, fn (DraftLine $line): bool => $line->changedFields($old) === []));
        }
        foreach ($kept as $at => $old) {
            $assign($at, isset($free[$at]) && $free[$at]->name === $old->name ? $at : null);
        }
        foreach ($kept as $at => $old) {
            $named = self::named($free, $old);
            $assign($at, count($named) === 1 && count(self::named($kept, $old)) === 1 ? array_key_first($named) : null);
        }

        return self::split($stored, array_values($lines));
    }

    /**
     * Řádky `$lines`, na které je rozdělená uložená položka (třeba obklad 20 m² na 10 a 10 m²), s jejím klíčem. Víc množství,
     * než položka měla, je položka navíc, ne rozdělení, a klíč nedostane.
     *
     * @param  list<DraftLine>  $stored
     * @param  list<DraftLine>  $lines
     * @return list<DraftLine>
     */
    private static function split(array $stored, array $lines): array
    {
        foreach (array_unique(array_filter(array_map(fn (DraftLine $line): ?int => $line->key, $stored), is_int(...))) as $key) {
            $whole = array_filter($stored, fn (DraftLine $line): bool => $line->key === $key);
            $parts = array_filter($lines, fn (DraftLine $line): bool => in_array($line->key, [null, $key], true)
                && array_all($whole, fn (DraftLine $old): bool => array_diff($line->changedFields($old), ['quantity']) === []));
            if (count($parts) > 1 && bccomp(self::quantity($parts), self::quantity($whole), 3) <= 0) {
                $lines = array_replace($lines, array_map(fn (DraftLine $line): DraftLine => $line->withKey($key), $parts));
            }
        }

        return array_values($lines);
    }

    /**
     * @param  array<int, DraftLine>  $lines
     * @return numeric-string
     */
    private static function quantity(array $lines): string
    {
        // Množství, které číslo není, odmítne až ocenění položky; tady se rozdělení jen nepozná.
        return array_reduce($lines, fn (string $sum, DraftLine $line): string => bcadd($sum, is_numeric($line->quantity) ? $line->quantity : '999999999', 3), '0');
    }

    /**
     * @param  array<int, DraftLine>  $among
     * @return array<int, DraftLine>
     */
    private static function named(array $among, DraftLine $like): array
    {
        return array_filter($among, fn (DraftLine $line): bool => $line->name === $like->name);
    }
}
