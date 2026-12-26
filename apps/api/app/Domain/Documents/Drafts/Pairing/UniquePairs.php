<?php

namespace App\Domain\Documents\Drafts\Pairing;

use Closure;

/**
 * Jednoznačné párování položek uložených a poslaných (stabilní klíč položka nemá): pár vznikne jen, když je podle
 * některého klíče jediný na obou stranách. Klíče se zkouší v pořadí a průchod se opakuje, dokud něco přiřazuje (pevný
 * bod): přiřazení jedné položky může udělat klíč jiné jedinečným, a výsledek tak nezávisí na pořadí.
 */
final class UniquePairs
{
    /**
     * @template TWanted of object
     * @template TOffered of object
     *
     * @param  array<int, TWanted>  $wanted  uložené položky, které hledají protějšek
     * @param  list<TWanted>  $rivals  další uložené položky, které protějšek nehledají, ale klíč jedinečný nedělají
     * @param  array<int, TOffered>  $offered  poslané položky
     * @param  non-empty-list<Closure(TWanted|TOffered): string>  $keys
     * @return array<int, int> klíč ve `$wanted` => klíč v `$offered`
     */
    public static function of(array $wanted, array $rivals, array $offered, array $keys): array
    {
        $pairs = [];
        do {
            $left = count($wanted);
            foreach ($wanted as $index => $line) {
                foreach ($keys as $key) {
                    $value = $key($line);
                    $offers = array_keys(array_map($key, $offered), $value, true);
                    if (count($offers) === 1 && count(array_keys(array_map($key, [...array_values($wanted), ...$rivals]), $value, true)) === 1) {
                        $pairs[$index] = $offers[0];
                        unset($wanted[$index], $offered[$pairs[$index]]);
                        break;
                    }
                }
            }
        } while ($wanted !== [] && count($wanted) < $left);

        return $pairs;
    }
}
