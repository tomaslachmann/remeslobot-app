<?php

namespace App\Domain\Assistant\Context;

use App\Domain\Company\Profile\TradesmanProfile;

/**
 * Údaje o řemeslníkovi ve vrstvě 4 kontextu (#571) jako data, každý na vlastním řádku. Chybějící
 * údaj se vynechá, takže si model nemá co domýšlet a firma bez údajů má text beze změny.
 */
final class TradesmanBrief
{
    /** @return list<string> */
    public static function lines(TradesmanProfile $profile): array
    {
        $lines = [];
        foreach (['Řemeslník (vlastník firmy)' => $profile->name, 'Obor' => $profile->trade, 'Region' => $profile->region] as $label => $value) {
            if ($value !== null) {
                $lines[] = "{$label}: {$value}";
            }
        }

        return $lines;
    }
}
