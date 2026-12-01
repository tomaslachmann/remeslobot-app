<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer\Claims\Appointment;

use App\Domain\Appointments\AppointmentDay;
use App\Domain\Appointments\Calendar\StoredAppointments;
use App\Domain\Assistant\Script\ScriptContent;
use App\Support\Time\TimeRange;

/**
 * Rada pro čas, který Bára řekla jako volný, ale v kalendáři ho mezitím zabral termín téhož zákazníka
 * (#812): typicky ho sama právě podržela. Nabídka to už není, je to jeho termín, a co o něm smí říct, ví
 * tvrzení `appointment`. Termín někoho jiného radu odsud nemá: obecnou radu dá tvrzení `free_window`.
 */
final readonly class OwnAppointmentAdvice
{
    public function __construct(private StoredAppointments $appointments, private AppointmentClaim $claim) {}

    /** Co má Bára říct místo času `$during` člena `$workerUserId`; `null` = v čase není termín tohoto zákazníka, ke kterému je rada. */
    public function of(string $workerUserId, TimeRange $during, ScriptContent $script): ?string
    {
        $ids = array_map(fn (AppointmentDay $day): string => $day->appointment_id, $this->appointments->occupying($workerUserId, $during));

        foreach (array_unique($ids) as $id) {
            $advice = $this->claim->ownAdvice(['appointment_id' => $id], $script);
            if ($advice !== null) {
                return $advice;
            }
        }

        return null;
    }
}
