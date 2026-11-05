<?php

namespace App\Domain\Dictation\Corrections;

use App\Domain\Crystallization\Delta\SlotCorrection;

/**
 * Otevřené opravy diktátu po dalším průchodu (rozhodnutí manažera k PR #466): oprava, kterou
 * pozdější okno nebo finální průchod platně vyřešily (ověřená oprava jednoho ze jmenovaných slotů
 * nad týmž úsekem), zaniká; oprava téhož úseku z pozdějšího průchodu nahradí dřívější, takže
 * finální průchod, který vidí celý diktát, rozhoduje, a návrh, který nová nemá, zůstane z dřívější.
 * Oprava bez citace se stejnými sloty je tatáž oprava a platná s citací má přednost. Jedna oprava je
 * jedna otázka.
 */
final class OpenCorrections
{
    /**
     * @param  list<OpenCorrection>  $open  dosud otevřené opravy
     * @param  list<OpenCorrection>  $raised  opravy se dvěma sloty z tohoto průchodu
     * @param  list<SlotCorrection>  $resolved  opravy jednoho slotu, které tento průchod přijal
     * @return list<OpenCorrection>
     */
    public static function after(array $open, array $raised, array $resolved): array
    {
        $kept = array_values(array_filter($open, fn (OpenCorrection $correction) => ! self::resolved($correction, $resolved)));

        foreach ($raised as $correction) {
            $same = array_filter($kept, fn (OpenCorrection $known) => $known->sameAs($correction));
            $first = array_key_first($same);

            if ($first === null) {
                $kept[] = $correction;
            } elseif ($correction->quote !== null || $kept[$first]->quote === null) {
                $kept[$first] = $correction->inheriting($kept[$first]);
            }
        }

        return array_values($kept);
    }

    /**
     * Sloty jmenované v otevřených opravách: dokud oprava není vyřešená, neztuhnou.
     *
     * @param  list<OpenCorrection>  $corrections
     * @return list<string>
     */
    public static function namedSlots(array $corrections): array
    {
        return array_values(array_unique(array_merge(...[[], ...array_map(fn (OpenCorrection $correction) => $correction->slots, $corrections)])));
    }

    /** @param  list<SlotCorrection>  $resolved */
    private static function resolved(OpenCorrection $correction, array $resolved): bool
    {
        foreach ($resolved as $single) {
            if ($correction->resolvedBy($single)) {
                return true;
            }
        }

        return false;
    }
}
