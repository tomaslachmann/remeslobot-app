<?php

namespace App\Domain\Appointments\Events;

use App\Domain\Appointments\Notices\ChangeNotices;
use App\Domain\Appointments\Notices\NoticedAppointment;

/**
 * Událost termínu, kterou jde říct větou „kdo a na kdy“ (#708). Když ji způsobil zákazník (nebo systém), je zprávou pro
 * řemeslníka ({@see ChangeNotices}): složka myšlení ji ukáže v `appointment_changes` a myšlení mu ji řekne
 * (`notify_tradesman`, #231; rozhodnutí zakladatele 4 v #27). Nástroje termínů ji vrací ve svém oznámení.
 */
interface ChangeNotice
{
    /**
     * Věta o změně pro řemeslníka, nebo `null`, když ji tahle událost nemá.
     * Věta zůstává v oznámení i ve složce, takže věta, která říká kdo a na kdy, je bere z `$appointment`:
     * ze záznamů, ne z payloadu, kde osobní údaje nemají co dělat (ADR 0040). `null` znamená, že termín
     * už nejde přečíst; událost kvůli tomu nesmí selhat.
     *
     * @param  array<string, mixed>  $payload
     */
    public function noticeText(array $payload, ?NoticedAppointment $appointment): ?string;
}
