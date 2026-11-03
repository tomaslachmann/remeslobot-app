<?php

namespace App\Domain\Appointments\Timers\EscalateUnconfirmed;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Events\AppointmentUnconfirmed;
use App\Domain\Appointments\Internal\AppointmentRecords;
use App\Domain\Appointments\Timers\Timer;
use Carbon\CarbonImmutable;

/**
 * Zákazník nepotvrdil do lhůty: termín se neuvolní a zůstane držený, dokud řemeslník neodpoví
 * na otázku „Uvolnit, nebo ještě počkat?“ (rozhodnutí zakladatele 6). Otázku založí konzument
 * události `appointment.unconfirmed`. Další časovač už není.
 */
final readonly class EscalateUnconfirmed implements Timer
{
    public const string NAME = 'escalate_unconfirmed';

    /** Kolik minut po začátku termínu otázka ještě smí přijít (zpoždění plánovače). */
    private const int GRACE_MINUTES = 5;

    public function name(): string
    {
        return self::NAME;
    }

    public function startsIn(): null
    {
        return null;
    }

    public function dueAt(Appointment $appointment): CarbonImmutable
    {
        return $appointment->hold_expires_at ?? CarbonImmutable::now();
    }

    public function fire(ActionContext $context, Appointment $appointment): void
    {
        // Otázka nesmí přijít po začátku termínu (review #185, L4). Lhůta končí nejpozději jím,
        // plánovač ji provede do pár minut; po delším výpadku, kdy termín už běží, se neptá
        // a termín zůstane čekat. Tolerance i to, co pak s termínem, je moje rozhodnutí
        // (implementace); zakladatel to nerozhodl.
        $started = CarbonImmutable::now() > $appointment->startsAt()->addMinutes(self::GRACE_MINUTES);
        $appointment->fill(['escalated_at' => $started ? null : CarbonImmutable::now()]);
        AppointmentRecords::schedule($appointment, null);
        AggregateVersion::advance($appointment, $appointment->version);
        $appointment->save();
        if (! $started) {
            $context->record(AppointmentUnconfirmed::class, $appointment->id, ['job_id' => $appointment->job_id]);
        }
    }
}
