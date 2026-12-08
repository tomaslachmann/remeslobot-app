<?php

namespace App\Domain\Assistant\Tools\AnswerAppointmentCard\Outcome;

use App\Domain\Events\EventLog;
use App\Support\Database\Wakeup;

/** Probuzení zápisem do logu událostí přes `LISTEN/NOTIFY`, stejně jako worker konzumentů ({@see Wakeup}). Mimo transakci. */
final readonly class EventLogWait implements EventWait
{
    public function wait(float $seconds): bool
    {
        return Wakeup::wait(EventLog::CHANNEL, $seconds);
    }
}
