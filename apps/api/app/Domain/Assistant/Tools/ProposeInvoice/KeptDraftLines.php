<?php

namespace App\Domain\Assistant\Tools\ProposeInvoice;

use App\Domain\Documents\Drafts\DraftLine;
use App\Domain\Documents\Drafts\Pairing\UniquePairs;

/**
 * Řádky upravovaného konceptu pro řádky volání, jejichž položka ceníku mezitím platit přestala (#524): řádek, který v
 * konceptu už je, drží své hodnoty. Páruje se celý seznam najednou a jedna k jedné ({@see UniquePairs}), takže další
 * řádek na tutéž vyřazenou položku je nový odkaz. Když zbylé řádky konceptu téže položky nedávají stejné hodnoty a
 * volání neřeklo dost, neuhádne se.
 */
final class KeptDraftLines
{
    /**
     * @param  list<DraftLine>  $draft  položky konceptu před zápisem
     * @param  array<int, SaidRetiredLine>  $said  podle pořadí ve volání
     * @return array<int, DraftLine|false> podle pořadí ve volání: řádek konceptu, `false`, když nejde říct který;
     *                                     chybějící klíč je nový odkaz
     */
    public static function pair(array $draft, array $said): array
    {
        $ids = array_column($said, 'priceListItemId');
        $stored = array_filter($draft, fn (DraftLine $line) => in_array($line->priceListItemId, $ids, true));
        $item = fn (DraftLine|SaidRetiredLine $line) => (string) $line->priceListItemId;
        $quantity = fn (DraftLine|SaidRetiredLine $line) => (float) $line->quantity;
        $keys = [
            fn (DraftLine|SaidRetiredLine $line) => serialize([$item($line), $line->name, $quantity($line), $line->unitPrice]),
            fn (DraftLine|SaidRetiredLine $line) => serialize([$item($line), $line->name, $quantity($line)]),
            fn (DraftLine|SaidRetiredLine $line) => serialize([$item($line), $line->name, $line->unitPrice]),
            fn (DraftLine|SaidRetiredLine $line) => serialize([$item($line), $line->name]),
            $item,
        ];
        $kept = [];
        foreach (UniquePairs::of($stored, [], $said, $keys) as $from => $to) {
            $kept[$to] = $stored[$from];
            unset($stored[$from]);
        }
        $rest = array_diff_key($said, $kept);
        // Řádky bez ceny napřed, ať je nerozhodne to, který řádek konceptu si vzal řádek s cenou.
        uasort($rest, fn (SaidRetiredLine $a, SaidRetiredLine $b) => ($a->unitPrice !== null) <=> ($b->unitPrice !== null));
        foreach ($rest as $position => $line) {
            $candidates = array_filter($stored, fn (DraftLine $old) => $old->priceListItemId === $line->priceListItemId);
            $candidates = array_filter($candidates, fn (DraftLine $old) => $old->unit === $line->unit) ?: $candidates;
            $candidates = array_filter($candidates, fn (DraftLine $old) => $old->unitPrice === $line->unitPrice) ?: $candidates;
            if ($candidates === []) {
                continue;
            }
            // Porovná se jen to, co by z řádku konceptu převzal: co volání řeklo, rozhodne samo.
            $taken = array_unique(array_map(fn (DraftLine $old) => serialize([
                $old->unit,
                $line->unitPrice === null ? [$old->unitPrice, $old->origin] : null,
                $line->vatCode === null ? [$old->vatCode, $old->vatEstimated] : null,
            ]), $candidates));
            if (count($taken) > 1) {
                $kept[$position] = false;

                continue;
            }
            $from = (int) array_key_first($candidates);
            $kept[$position] = $stored[$from];
            unset($stored[$from]);
        }

        return $kept;
    }
}
