<?php

namespace App\Domain\Appointments\Timers\EscalateUnconfirmed;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Events\AppointmentUnconfirmed;
use App\Domain\Appointments\Internal\AppointmentRecords;
use App\Domain\Appointments\Internal\AppointmentStates;
use App\Domain\Appointments\Lifecycle\Command;
use App\Domain\Appointments\Lifecycle\Lifecycle;
use App\Domain\Appointments\Timers\Timer;
use Carbon\CarbonImmutable;

/**
 * Zákazník nepotvrdil do lhůty: termín se neuvolní a zůstane držený, dokud řemeslník neodpoví
 * na otázku „Uvolnit, nebo ještě počkat?“ (rozhodnutí zakladatele 6). Otázku založí konzument
 * události `appointment.unconfirmed` s verzí termínu, aby stará odpověď nezměnila novější čas.
 * Další časovač už není. Termín, který už začal, se místo otázky uvolní.
 */
final readonly class EscalateUnconfirmed implements Timer
{
    public const string NAME = 'escalate_unconfirmed';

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
        // Otázka nesmí přijít po začátku termínu (review #185, L4). Termín, který už začal (lhůta
        // končila jeho začátkem, nebo výpadek plánovače), se uvolní a řemeslník dostane oznámení
        // (zakladatel k review #185, kolo 2: „Uvolnit a oznámit řemeslníkovi“). „Ještě počkat“
        // by tam už nic neprodloužilo (N2).
        if (CarbonImmutable::now() >= $appointment->startsAt()) {
            AppointmentStates::apply($context, $appointment, Lifecycle::transition(Command::Expire, $appointment->state, null));

            return;
        }
        $appointment->fill(['escalated_at' => CarbonImmutable::now()]);
        AppointmentRecords::schedule($appointment, null);
        AggregateVersion::advance($appointment, $appointment->version);
        $appointment->save();
        $context->record(AppointmentUnconfirmed::class, $appointment->id, ['job_id' => $appointment->job_id, 'version' => $appointment->version]);
    }
}
