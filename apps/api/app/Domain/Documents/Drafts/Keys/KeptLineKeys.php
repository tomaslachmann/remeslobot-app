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
 * 1. položka shodná ve všech polích (nezměněná, ať stojí kdekoli);
 * 2. položka na stejném místě se stejným názvem (změnila se cena, množství, jednotka nebo sazba);
 * 3. položka s názvem, který má mezi zbylými uloženými i mezi zbylými poslanými jen jedna (posunutá a změněná).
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
        $kept = array_filter($stored, fn (DraftLine $line): bool => $line->key !== null && ! in_array($line->key, $given, true));
        $free = array_filter($lines, fn (DraftLine $line): bool => $line->key === null);
        $rules = [
            fn (DraftLine $old, int $at): array => array_filter($free, fn (DraftLine $line): bool => $line->changedFields($old) === []),
            fn (DraftLine $old, int $at): array => array_filter($free, fn (DraftLine $line, int $index): bool => $index === $at && $line->name === $old->name, ARRAY_FILTER_USE_BOTH),
            fn (DraftLine $old, int $at): array => count(self::named($kept, $old)) === 1 && count(self::named($free, $old)) === 1 ? self::named($free, $old) : [],
        ];
        foreach ($rules as $rule) {
            foreach ($kept as $at => $old) {
                $match = $rule($old, $at);
                if ($match !== []) {
                    // Nezměněná položka na svém místě má přednost před stejnou položkou jinde.
                    $to = isset($match[$at]) ? $at : array_key_first($match);
                    $lines[$to] = $lines[$to]->withKey($old->key);
                    unset($kept[$at], $free[$to]);
                }
            }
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
