<?php

namespace App\Domain\Documents\Drafts\Sources;

use App\Domain\Documents\Actions\ReviseInvoiceDraft;
use App\Domain\Documents\Drafts\DraftLine;

/**
 * Zdroj položky, která v konceptu už je, drží server, ne volající (#1464, review #2154 S1): úprava větou posílá úplný
 * seznam a model ID nákladu a položky účtenky opisuje nespolehlivě; kdyby zdroj vynechal, náklad by se uvolnil a šel
 * přeúčtovat podruhé. Úprava konceptu ({@see ReviseInvoiceDraft}) i `propose_invoice` proto položce bez zdroje převezmou
 * zdroj uložené položky téže identity. Zdroj ve vstupu slouží jen k přidání nové položky.
 *
 * Identita položky (stabilní klíč položka nemá), jen přesnou shodou, jedna k jedné (review #2154 k2 S1):
 * 0. položka shodná ve všech polích kromě zdroje;
 * 1. položka na stejném místě se stejným názvem;
 * 2. položka s názvem, který má jen jedna ze zbylých poslaných položek bez zdroje a zároveň jen jedna ze zbylých
 *    uložených položek: se zdrojem i bez něj, pokud ji vstup nenese beze změny (review #2154 k3 L2); mezi několika
 *    stejnými názvy rozhodne jen jedinečná cena za jednotku. Průchod se opakuje, dokud něco přiřazuje (pevný bod):
 *    přiřazení jednoho zdroje může udělat název jiného jedinečným, a výsledek tak nezávisí na pořadí ani na tom,
 *    kolikrát se párování pustí (nástroj a úprava konceptu ho pouštějí oba, review #2154 k3 L1).
 * Zdroj, který nejde přiřadit jednoznačně, se na cizí položku nepřilepí: zmizí a Bára se to dozví ({@see self::lost()}).
 * Zdroje, které vstup už nese, se odečtou podle celého klíče (náklad + položka účtenky), takže druhý běh nic nezmění.
 */
final class KeptSources
{
    /**
     * Položky `$lines` se zdrojem převzatým z uložených položek `$stored`.
     *
     * @param  list<DraftLine>  $stored  položky konceptu před úpravou
     * @param  list<DraftLine>  $lines  úplný seznam z úpravy
     * @return list<DraftLine>
     */
    public static function onto(array $stored, array $lines): array
    {
        $kept = self::unmatched($stored, $lines);
        $orphans = self::orphans($stored, $lines);
        $free = array_filter($lines, fn (DraftLine $line) => ! $line->sourced());
        $assign = function (int $from, int $to) use (&$kept, &$free, &$lines): void {
            $lines[$to] = $lines[$to]->withSourceOf($kept[$from]);
            unset($kept[$from], $free[$to]);
        };

        foreach ($kept as $index => $source) {
            $same = array_filter($free, fn (DraftLine $line) => $line->changedFields($source) === [DraftLine::SOURCE]);
            if ($same !== []) {
                $assign($index, isset($same[$index]) ? $index : (int) array_key_first($same));
            }
        }
        foreach ($kept as $index => $source) {
            if (isset($free[$index]) && $free[$index]->name === $source->name) {
                $assign($index, $index);
            }
        }
        do {
            $left = count($kept);
            foreach ($kept as $index => $source) {
                $rivals = [...array_values($kept), ...$orphans];
                $named = [self::alike($rivals, $source, false), self::alike($free, $source, false)];
                $priced = [self::alike($rivals, $source, true), self::alike($free, $source, true)];
                if (count($named[0]) === 1 && count($named[1]) === 1) {
                    $assign($index, (int) array_key_first($named[1]));
                } elseif (count($priced[0]) === 1 && count($priced[1]) === 1) {
                    $assign($index, (int) array_key_first($priced[1]));
                }
            }
        } while ($kept !== [] && count($kept) < $left);

        return array_values($lines);
    }

    /**
     * Uložené položky se zdrojem, jejichž zdroj nový seznam `$lines` (už s převzatými zdroji) nenese: odebrané
     * i ty, které nešly přiřadit jednoznačně.
     *
     * @param  list<DraftLine>  $stored
     * @param  list<DraftLine>  $lines
     * @return array<int, DraftLine> podle pořadí v `$stored`
     */
    public static function lost(array $stored, array $lines): array
    {
        return self::unmatched($stored, $lines);
    }

    /**
     * Uložené položky se zdrojem bez zdrojů, které `$lines` nesou (multimnožina podle celého klíče).
     *
     * @param  list<DraftLine>  $stored
     * @param  list<DraftLine>  $lines
     * @return array<int, DraftLine>
     */
    private static function unmatched(array $stored, array $lines): array
    {
        $sent = array_count_values(array_map(self::key(...), array_filter($lines, fn (DraftLine $line) => $line->sourced())));
        $unmatched = [];
        foreach ($stored as $index => $line) {
            $key = self::key($line);
            if ($line->sourceCostId === null) {
                continue;
            }
            if (($sent[$key] ?? 0) > 0) {
                $sent[$key]--;
            } else {
                $unmatched[$index] = $line;
            }
        }

        return $unmatched;
    }

    /**
     * Uložené položky bez zdroje, které vstup nenese beze změny (jedna k jedné): odebrané nebo upravené. Zdroj jiné
     * položky téhož názvu se na ně nesmí přilepit, proto se počítají mezi stejné názvy.
     *
     * @param  list<DraftLine>  $stored
     * @param  list<DraftLine>  $lines
     * @return list<DraftLine>
     */
    private static function orphans(array $stored, array $lines): array
    {
        $sent = array_filter($lines, fn (DraftLine $line) => ! $line->sourced());
        $orphans = [];
        foreach (array_filter($stored, fn (DraftLine $line) => ! $line->sourced()) as $line) {
            $copy = array_key_first(array_filter($sent, fn (DraftLine $other) => $other->changedFields($line) === []));
            if ($copy === null) {
                $orphans[] = $line;
            } else {
                unset($sent[$copy]);
            }
        }

        return $orphans;
    }

    /**
     * Položky `$among` se stejným názvem jako `$source` (s `$priced` i se stejnou cenou za jednotku).
     *
     * @param  array<int, DraftLine>  $among
     * @return array<int, DraftLine>
     */
    private static function alike(array $among, DraftLine $source, bool $priced): array
    {
        return array_filter($among, fn (DraftLine $line) => $line->name === $source->name && (! $priced || $line->unitPrice === $source->unitPrice));
    }

    private static function key(DraftLine $line): string
    {
        return strtolower(($line->sourceCostId ?? '').':'.($line->sourceReceiptLineId ?? ''));
    }
}
