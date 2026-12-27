<?php

namespace App\Domain\Appointments\Timers\EscalateUnconfirmed;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\Rejection;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Consumers\UnconfirmedAppointments;
use App\Domain\Appointments\Events\AppointmentUnconfirmed;
use App\Domain\Appointments\Internal\AppointmentRecords;
use App\Domain\Appointments\Internal\AppointmentStates;
use App\Domain\Appointments\Lifecycle\Command;
use App\Domain\Appointments\Lifecycle\Lifecycle;
use App\Domain\Appointments\Timers\AppointmentTimers;
use App\Domain\Appointments\Timers\ReleaseUnconfirmed\ReleaseUnconfirmed;
use App\Domain\Appointments\Timers\Timer;
use App\Domain\Company\Company;
use App\Domain\Rooms\Outbound\QuietHours;
use Carbon\CarbonImmutable;

/**
 * Zákazník nepotvrdil do lhůty: časovač zapíše událost `appointment.unconfirmed` s verzí termínu. Jestli ho Bára uvolní,
 * nebo se řemeslníka zeptá „Uvolnit, nebo ještě počkat?“, rozhodne podle dohody konzument té události
 * ({@see UnconfirmedAppointments}, zakladatel 23. 12. 2026).
 * V noci událost nevznikne a časovač počká na ráno ({@see QuietHours::nightOver()}): řemeslníkovi v noci nepřijde otázka
 * ani oznámení (zakladatel 26. 12. 2026: „Ano, držet i je (Doporučeno)“, #2480).
 * Termín, který už začal, i přesun, jehož původní termín už začal, se uvolní rovnou
 * ({@see Appointment::awaitsAtMostUntil()}); jinak se uvolní v tu chvíli, pokud ho do té doby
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
        // Stejně přesun, jehož původní termín začal: původní platí dál (zakladatel 23. 12. 2026).
        if ($now >= $appointment->awaitsAtMostUntil()) {
            AppointmentStates::apply($context, $appointment, Lifecycle::transition(Command::Expire, $appointment->state, null));

            return;
        }
        // V noci se řemeslníka neptá ani mu neoznamuje uvolnění: rozhodne se až ráno (#2480). Začne-li termín dřív, uvolní se jeho začátkem.
        $morning = min(QuietHours::nightOver(Company::current(), $now), $appointment->awaitsAtMostUntil());
        if ($now < $morning) {
            $appointment->fill(['timer_at' => $morning]);
            AggregateVersion::advance($appointment, $appointment->version);
            $appointment->save();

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
