<?php

namespace App\Domain\CustomerPortal\Appointments;

use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\EndReason;
use App\Domain\Calendar\AppointmentState;

/**
 * Které termíny zakázky odkazu portál ukáže (rozhodnutí orchestrátora 22. 11. 2026, #35): všechny živé
 * (čekající a domluvené, i čekající přesun vedle původního domluveného); když žádný není, poslední
 * skončený kromě nahrazeného potvrzeným přesunem a přesunu, který skončil se zrušeným původním: ten
 * příběh nese původní termín. Totéž pravidlo hlídá výběr nového času po uvolnění ({@see self::hasLive()}):
 * uvolněný termín je na stránce jen bez živého termínu, a tak jen bez něj z něj jde vybrat nová žádost.
 * Čte ve firmě z kontextu volajícího.
 */
final class JobAppointments
{
    /** Skončené termíny, které stránka neukáže: jejich příběh nese jiný termín. */
    private const array UNTOLD = [EndReason::Superseded, EndReason::OriginalCancelled];

    /** @return list<Appointment> */
    public static function shown(string $jobId): array
    {
        $all = Appointment::ofJob($jobId)->get();
        $live = $all->filter(fn (Appointment $appointment) => $appointment->state->occupiesTime());
        if ($live->isNotEmpty()) {
            return array_values($live->all());
        }
        $last = $all->reject(fn (Appointment $appointment) => in_array($appointment->end_reason, self::UNTOLD, true))->last();

        return $last === null ? [] : [$last];
    }

    /** Má zakázka živý termín (čeká nebo je domluvený)? */
    public static function hasLive(string $jobId): bool
    {
        $live = array_filter(AppointmentState::cases(), fn (AppointmentState $state) => $state->occupiesTime());

        return Appointment::ofJob($jobId)->whereIn('state', array_column($live, 'value'))->exists();
    }
}
