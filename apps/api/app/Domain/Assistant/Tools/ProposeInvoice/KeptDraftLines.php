<?php

namespace App\Domain\Assistant\Tools\ProposeInvoice;

use App\Domain\Documents\Drafts\DraftLine;

/**
 * Které řádky upravovaného konceptu může být řádek volání, jehož položka ceníku mezitím platit přestala (#524). Tady se
 * nevybírá ani nehádá: co mají všichni kandidáti společné, smí řádek převzít; na to, v čem se liší a co volání neřeklo,
 * se nástroj zeptá ({@see SaidInvoiceLines}). Rozhoduje se nad celým seznamem řádků téže položky:
 * 1. opis ({@see SaidRetiredLine::copies()}) patří svému řádku konceptu a ten už nikomu jinému;
 * 2. zbylý řádek může být kterýkoli zbylý řádek konceptu; má-li některý z nich stejný název, jen ten;
 * 3. řádky nad počet řádků konceptu jsou nové odkazy a kandidáta nemají, nejdřív ty s názvem, který v konceptu není.
 * Upravený řádek se tak pozná, když jsou ostatní opsané. Shoda jen v množství nebo jen v ceně nerozhoduje: „12 za 300“ může být
 * zlevněný řádek 12 × 350 i navýšený řádek 2 × 300.
 */
final class KeptDraftLines
{
    /**
     * @param  list<DraftLine>  $draft  položky konceptu před zápisem
     * @param  array<int, SaidRetiredLine>  $said  podle pořadí ve volání
     * @return array<int, list<DraftLine>> podle pořadí ve volání; prázdný seznam je nový odkaz
     */
    public static function candidates(array $draft, array $said): array
    {
        $found = [];
        foreach (array_unique(array_column($said, 'priceListItemId')) as $item) {
            $found += self::ofItem(
                array_filter($draft, fn (DraftLine $line) => $line->priceListItemId === $item),
                array_filter($said, fn (SaidRetiredLine $line) => $line->priceListItemId === $item),
            );
        }

        return $found;
    }

    /**
     * @param  array<int, DraftLine>  $stored
     * @param  array<int, SaidRetiredLine>  $said
     * @return array<int, list<DraftLine>>
     */
    private static function ofItem(array $stored, array $said): array
    {
        // Pevné pořadí podle obsahu: na pořadí v konceptu nezávisí ani původ převzatý z řádků, které se liší jen jím.
        uasort($stored, fn (DraftLine $a, DraftLine $b) => strcmp(serialize($a), serialize($b)));

        $found = [];
        do {
            $copies = self::copies($stored, $said);
            foreach ($copies as $position => $from) {
                $found[$position] = [$stored[$from]];
                unset($stored[$from], $said[$position]);
            }
        } while ($copies !== []);

        // Nový odkaz je nejdřív řádek s názvem, který mezi zbylými řádky konceptu není, teprve pak poslední ve volání.
        $known = array_filter($said, fn (SaidRetiredLine $line) => in_array($line->name, array_column($stored, 'name'), true));
        $new = array_slice($known + $said, count($stored), preserve_keys: true);
        foreach ($said as $position => $line) {
            $named = array_filter($stored, fn (DraftLine $old) => $old->name === $line->name);
            $rivals = array_filter($said, fn (SaidRetiredLine $other) => $other->name === $line->name);
            $found[$position] = isset($new[$position]) ? [] : array_values(count($named) >= count($rivals) ? $named : $stored);
        }

        return $found;
    }

    /**
     * Opisy, které mají jediný možný řádek konceptu (nebo víc řádků se stejnými hodnotami) a je jich nejvýš tolik, kolik
     * takových řádků. Odebrání těchto dvojic může zjednoznačnit další opis, proto se volá opakovaně.
     *
     * @param  array<int, DraftLine>  $stored
     * @param  array<int, SaidRetiredLine>  $said
     * @return array<int, int> pořadí ve volání => pořadí v konceptu
     */
    private static function copies(array $stored, array $said): array
    {
        $kinds = [];
        foreach ($stored as $from => $line) {
            $kinds[serialize([$line->name, (float) $line->quantity, $line->unit, $line->unitPrice, $line->vatCode, $line->vatEstimated])][] = $from;
        }
        $claims = [];
        foreach ($said as $position => $line) {
            $matching = array_keys(array_filter($kinds, fn (array $same) => $line->copies($stored[$same[0]])));
            if (count($matching) === 1) {
                $claims[$matching[0]][] = $position;
            }
        }
        $copies = [];
        foreach ($claims as $kind => $positions) {
            if (count($positions) <= count($kinds[$kind])) {
                $copies += array_combine($positions, array_slice($kinds[$kind], 0, count($positions)));
            }
        }

        return $copies;
    }
}
