<?php

namespace App\Domain\Documents\Drafts\Sources;

use App\Domain\Documents\Actions\ReviseInvoiceDraft;
use App\Domain\Documents\Drafts\DraftLine;

/**
 * Zdroj položky, která v konceptu už je, drží server, ne volající (#1464, review #2154 S1): úprava větou posílá úplný
 * seznam a model ID nákladu a položky účtenky opisuje nespolehlivě; kdyby zdroj vynechal, náklad by se tiše uvolnil
 * a šel přeúčtovat podruhé. Úprava konceptu ({@see ReviseInvoiceDraft}) proto položce bez zdroje převezme zdroj uložené
 * položky téže identity; zdroj zmizí jen s odebráním položky. Zdroj ve vstupu slouží jen k přidání nové položky.
 *
 * Identita položky (stabilní klíč položka nemá): koncept páruje položky podle pořadí (`DraftLines::changes()`, karta),
 * takže napřed položka na stejném místě se stejným názvem; když se pořadí posunulo (odebraná nebo vložená položka),
 * jediná položka jinde s přesně stejným názvem a cenou za jednotku. Přesná shoda řetězců, nic se nevykládá.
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
        $sent = array_map(fn (DraftLine $line) => strtolower((string) $line->sourceReceiptLineId), $lines);
        // Položka účtenky, kterou vstup sám nese, se nepřebírá podruhé (smí být v konceptu jednou); náklad bez položky
        // účtenky smí být rozepsaný do víc položek.
        $kept = array_filter($stored, fn (DraftLine $line) => $line->sourceCostId !== null
            && ($line->sourceReceiptLineId === null || ! in_array(strtolower($line->sourceReceiptLineId), $sent, true)));
        $free = array_filter($lines, fn (DraftLine $line) => ! $line->sourced());

        foreach ($kept as $index => $source) {
            if (isset($free[$index]) && $free[$index]->name === $source->name) {
                $lines[$index] = $lines[$index]->withSourceOf($source);
                unset($free[$index], $kept[$index]);
            }
        }
        foreach ($kept as $source) {
            $same = array_filter($free, fn (DraftLine $line) => $line->name === $source->name && $line->unitPrice === $source->unitPrice);
            if (count($same) === 1) {
                $index = array_key_first($same);
                $lines[$index] = $lines[$index]->withSourceOf($source);
                unset($free[$index]);
            }
        }

        return array_values($lines);
    }
}
