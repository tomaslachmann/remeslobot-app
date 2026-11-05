<?php

namespace App\Domain\Dictation\Corrections;

use App\Domain\Crystallization\Block;

/**
 * Otevřené opravy diktátu po dalším průchodu (rozhodnutí manažera k PR #466): oprava téhož úseku
 * z pozdějšího průchodu nahradí dřívější, takže finální průchod, který vidí celý diktát, rozhoduje,
 * a návrh, který nová nemá, zůstane z dřívější. Oprava bez citace se stejnými sloty je tatáž oprava
 * a platná s citací má přednost. Slot, který se změnil nebo už návrh drží, z opravy vypadne a oprava
 * bez návrhu zaniká ({@see OpenCorrection::after()}). Jedna oprava je jedna otázka.
 */
final class OpenCorrections
{
    /**
     * @param  list<OpenCorrection>  $open  dosud otevřené opravy
     * @param  list<OpenCorrection>  $raised  opravy se dvěma sloty z tohoto průchodu
     * @param  Block  $before  blok před průchodem
     * @param  Block  $after  blok po průchodu
     * @return list<OpenCorrection>
     */
    public static function after(array $open, array $raised, Block $before, Block $after): array
    {
        $kept = $open;

        foreach ($raised as $correction) {
            $same = array_filter($kept, fn (OpenCorrection $known) => $known->sameAs($correction));
            $first = array_key_first($same);

            if ($first === null) {
                $kept[] = $correction;
            } elseif ($correction->quote !== null || $kept[$first]->quote === null) {
                $kept[$first] = $correction->inheriting($kept[$first]);
            }
        }

        return array_values(array_filter(array_map(fn (OpenCorrection $correction) => $correction->after($before, $after), $kept)));
    }
}
