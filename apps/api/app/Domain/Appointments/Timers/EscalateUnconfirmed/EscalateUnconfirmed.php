<?php

namespace App\Domain\Appointments\Timers\EscalateUnconfirmed;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\Rejection;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Events\AppointmentUnconfirmed;
use App\Domain\Appointments\Internal\AppointmentRecords;
use App\Domain\Appointments\Internal\AppointmentStates;
use App\Domain\Appointments\Lifecycle\Command;
use App\Domain\Appointments\Lifecycle\Lifecycle;
use App\Domain\Appointments\Timers\AppointmentTimers;
use App\Domain\Appointments\Timers\ReleaseUnconfirmed\ReleaseUnconfirmed;
use App\Domain\Appointments\Timers\Timer;
use Carbon\CarbonImmutable;

/**
 * Zákazník nepotvrdil do lhůty: termín zůstane držený a řemeslník dostane otázku „Uvolnit, nebo
 * ještě počkat?“ (rozhodnutí zakladatele 6). Otázku založí konzument události `appointment.unconfirmed` s verzí termínu, aby stará odpověď nezměnila novější čas.
 * Termín, který už začal, se místo otázky uvolní; jinak se uvolní začátkem, pokud ho do té doby
 * nikdo nepotvrdí ani neprodlouží ({@see ReleaseUnconfirmed}).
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

    /** @throws Rejection */
    public function fire(ActionContext $context, Appointment $appointment): void
    {
        $now = CarbonImmutable::now();
        // Otázka nesmí přijít po začátku termínu (review #185, L4). Termín, který už začal (lhůta
        // končila jeho začátkem, nebo výpadek plánovače), se uvolní a řemeslník dostane oznámení
        // (zakladatel k review #185, kolo 2: „Uvolnit a oznámit řemeslníkovi“; oznámení dá myšlení, kód jen
        // za podnět, který stráž zahodí nebo sloučí do porady, #231). „Ještě počkat“ by tam už nic neprodloužilo (N2).
        if ($now >= $appointment->startsAt()) {
            AppointmentStates::apply($context, $appointment, Lifecycle::transition(Command::Expire, $appointment->state, null));

            return;
        }
        // Bez odpovědi (nebo s pozdní) se termín začátkem uvolní: nic nesmí viset.
        $appointment->fill(['escalated_at' => $now]);
        AppointmentRecords::schedule($appointment, app(AppointmentTimers::class)->get(ReleaseUnconfirmed::NAME));
        AggregateVersion::advance($appointment, $appointment->version);
        $appointment->save();
        $context->record(AppointmentUnconfirmed::class, $appointment->id, ['job_id' => $appointment->job_id, 'version' => $appointment->version]);
    }
}
