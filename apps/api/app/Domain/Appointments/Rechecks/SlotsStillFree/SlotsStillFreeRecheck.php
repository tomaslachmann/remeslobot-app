<?php

namespace App\Domain\Appointments\Rechecks\SlotsStillFree;

use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Booking\AlternativeSlots;
use App\Domain\Appointments\Templates\AppointmentMessageKey;
use App\Domain\Rooms\Outbound\Rechecks\Recheck;
use App\Domain\Rooms\RoomMessage;
use App\Support\Time\TimeRange;
use Carbon\CarbonImmutable;

/**
 * Omluva s nabídkou dvou jiných časů (`apology_two_slots`, #231 část 4) čeká na odeslání (tiché hodiny, okno firmy)
 * a některý z nabízených časů mezitím obsadili: zákazník by si vybral čas, který už není, a podruhé slyšel, že nevyjde
 * (review #1349 S2). Zpráva neodejde. Časy nese klíč zprávy ({@see AppointmentMessageKey::released()}) a ptá se na ně
 * stejně jako u času, který Bára už nabídla ({@see AlternativeSlots::stillFree()}). Stažená zpráva je podnět myšlení,
 * které může poslat omluvu s jinými časy. Ostatních zpráv se to netýká.
 */
final readonly class SlotsStillFreeRecheck implements Recheck
{
    public function name(): string
    {
        return 'offered_slots_taken';
    }

    /** Obsazený čas nejde nabídnout ani se souhlasem řemeslníka. */
    public function askOnRetry(): bool
    {
        return false;
    }

    public function stillValid(RoomMessage $message): bool
    {
        $key = (string) $message->idempotency_key;
        $slots = AppointmentMessageKey::releasedSlotsOf($key);
        if ($slots === []) {
            return true;
        }
        $worker = Appointment::query()->whereKey(AppointmentMessageKey::releasedOf($key))->value('worker_user_id');
        $free = app(AlternativeSlots::class);
        $now = CarbonImmutable::now();

        return is_string($worker) && array_all($slots, fn (TimeRange $slot): bool => $free->stillFree($worker, $slot, $now));
    }
}
