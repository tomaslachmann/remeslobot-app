<?php

namespace App\Domain\Appointments\Timers\ReleaseUnconfirmed;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\Rejection;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Internal\AppointmentStates;
use App\Domain\Appointments\Lifecycle\Command;
use App\Domain\Appointments\Lifecycle\Lifecycle;
use App\Domain\Appointments\Releases\UnconfirmedRelease;
use App\Domain\Appointments\Timers\EscalateUnconfirmed\EscalateUnconfirmed;
use App\Domain\Appointments\Timers\Timer;
use App\Domain\Rules\Activities\Activities;
use Carbon\CarbonImmutable;

/**
 * Termín čekající na zákazníka, který po lhůtě neuvolnila dohoda ani řemeslník, nikde nevisí: uvolní se
 * (`unconfirmed`) a řemeslník dostane oznámení (dá mu ho myšlení, kód jen za podnět, který stráž zahodí
 * nebo sloučí do porady, #231). Kdy (zakladatel 3. 11. 2026, bod 7, a k review #185, kolo 2):
 * - po prodloužené lhůtě („Ještě počkat“), kterou počítá stejná definice jako u nabídky;
 * - jinak začátkem termínu, u přesunu nejpozději začátkem původního ({@see Appointment::awaitsAtMostUntil()}), ať řemeslník neodpověděl, nebo odpoví pozdě.
 * Prodlouženou lhůtou se termín uvolní, jen když je uvolňování zapnuté ({@see UnconfirmedRelease}, #2540): „Ještě počkat“ je
 * prodloužení čekání, ne souhlas s uvolněním. Vypnuté drží termín do jeho začátku.
 * Druhá otázka nepřijde. Naplánuje ho uplynutí lhůty ({@see EscalateUnconfirmed}) a prodloužení.
 */
final readonly class ReleaseUnconfirmed implements Timer
{
    public const string NAME = 'release_unconfirmed';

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
        return $appointment->hold_extended_at !== null && $appointment->hold_expires_at !== null
            ? $appointment->hold_expires_at
            : $appointment->awaitsAtMostUntil();
    }

    /** @throws Rejection */
    public function fire(ActionContext $context, Appointment $appointment): void
    {
        $start = $appointment->awaitsAtMostUntil();
        if (CarbonImmutable::now() < $start && ! app(Activities::class)->enabled(UnconfirmedRelease::NAME)) {
            $appointment->fill(['timer_at' => $start]);
            AggregateVersion::advance($appointment, $appointment->version);
            $appointment->save();

            return;
        }
        AppointmentStates::apply($context, $appointment, Lifecycle::transition(Command::Expire, $appointment->state, null));
    }
}
