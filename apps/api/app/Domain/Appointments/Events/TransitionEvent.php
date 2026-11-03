<?php

namespace App\Domain\Appointments\Events;

use App\Domain\Appointments\Appointment;
use App\Domain\Events\EventType;

/**
 * Událost přechodu automatu termínu do domluveného, uvolněného nebo zrušeného stavu. Řádek
 * tabulky automatu nese její třídu, takže se zápis události podle stavu nevětví.
 */
interface TransitionEvent extends EventType
{
    /**
     * Payload podle termínu po přechodu.
     *
     * @param  string|null  $superseded  původní termín, který potvrzený přesun nahradil
     * @return array<string, mixed>
     */
    public function payloadOf(Appointment $appointment, ?string $superseded): array;
}
