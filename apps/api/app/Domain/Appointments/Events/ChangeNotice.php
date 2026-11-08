<?php

namespace App\Domain\Appointments\Events;

use App\Domain\Appointments\Notices\NoticedAppointment;

/**
 * Událost termínu, o které se řemeslník dozví oznámením, když ji způsobil zákazník
 * (rozhodnutí zakladatele 4 v #27: o každé změně push řemeslníkovi).
 */
interface ChangeNotice
{
    /**
     * Text oznámení pro řemeslníka, nebo `null`, když tahle událost oznámení nemá.
     * Text se ukládá do návrhu při vzniku, takže věta, která říká kdo a na kdy, je bere z `$appointment`:
     * ze záznamů, ne z payloadu, kde osobní údaje nemají co dělat (ADR 0040). `null` znamená, že termín
     * už nejde přečíst; událost kvůli tomu nesmí selhat.
     *
     * @param  array<string, mixed>  $payload
     */
    public function noticeText(array $payload, ?NoticedAppointment $appointment): ?string;
}
