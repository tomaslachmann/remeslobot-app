<?php

namespace App\Domain\Appointments\Events;

/**
 * Událost termínu, o které se řemeslník dozví oznámením, když ji způsobil zákazník
 * (rozhodnutí zakladatele 4 v #27: o každé změně push řemeslníkovi).
 */
interface ChangeNotice
{
    /**
     * Text oznámení pro řemeslníka, nebo `null`, když tahle událost oznámení nemá.
     * Podrobnosti (kdo, kdy) ukáže aplikace podle termínu, ke kterému oznámení patří.
     *
     * @param  array<string, mixed>  $payload
     */
    public function noticeText(array $payload): ?string;
}
