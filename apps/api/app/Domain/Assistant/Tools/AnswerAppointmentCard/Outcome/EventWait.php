<?php

namespace App\Domain\Assistant\Tools\AnswerAppointmentCard\Outcome;

/**
 * Čekání na další zápis do logu událostí ({@see EventLogWait}); testy ho nahradí během konzumentů, protože worker
 * v nich neběží.
 */
interface EventWait
{
    /** Počká nejvýš `$seconds` na zápis do logu; `false` = nic nepřišlo (strop, nebo čekání skončilo jinak). */
    public function wait(float $seconds): bool;
}
