<?php

namespace App\Domain\Documents\Drafts\Keys;

use App\Domain\Documents\Actions\ReviseInvoiceDraft;
use App\Domain\Documents\Drafts\DraftLine;

/**
 * Klíč řádku položky, která v konceptu faktury už je, drží server, ne volající (#2563): úprava větou i na kartě posílá
 * úplný seznam položek bez klíčů a sleva na položku se drží klíčem. Úprava konceptu ({@see ReviseInvoiceDraft}) proto
 * položce bez klíče převezme klíč uložené položky téže identity; klíč ve vstupu nese jen položka převzatá z nabídky.
 *
 * Identita položky, jen přesnou shodou a jedna k jedné, v tomhle pořadí:
 * 1. položka shodná ve všech polích na stejném místě;
 * 2. položka shodná ve všech polích jinde (posunutá);
 * 3. položka na stejném místě se stejným názvem (změnila se cena, množství, jednotka nebo sazba);
 * 4. položka s názvem, který má mezi zbylými uloženými i mezi zbylými poslanými jen jedna (posunutá a změněná).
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

        return array_values($lines);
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
