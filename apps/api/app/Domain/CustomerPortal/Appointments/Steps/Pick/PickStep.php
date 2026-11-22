<?php

namespace App\Domain\CustomerPortal\Appointments\Steps\Pick;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Appointments;
use App\Domain\Calendar\AppointmentState;
use App\Domain\CustomerPortal\Appointments\JobAppointments;
use App\Domain\CustomerPortal\Appointments\Steps\PortalStep;
use App\Domain\CustomerPortal\Appointments\Steps\PortalStepInput;

/**
 * Po uvolnění vybraný čas: nová žádost k téže zakázce, u téhož pracovníka a stejného druhu, která
 * čeká na řemeslníka. Jen u uvolněného termínu a jen dokud zakázka nemá živý termín, stejně jako
 * na stránce ({@see JobAppointments}): jinak by šlo z jednoho uvolněného termínu založit žádostí
 * kolik chce (klíč volí klient).
 */
final readonly class PickStep implements PortalStep
{
    /** Výběr času po uvolnění, když zakázka mezitím dostala živý termín. */
    public const string LIVE_APPOINTMENT = 'live_appointment';

    public function __construct(private Appointments $appointments) {}

    public function name(): string
    {
        return 'pick';
    }

    public function run(Actor $actor, Appointment $appointment, PortalStepInput $input): ?Result
    {
        return match (true) {
            $appointment->state !== AppointmentState::Released => null,
            $input->jobHasLiveAppointment => PortalStepInput::rejected(self::LIVE_APPOINTMENT, 'Zakázka už má živý termín.'),
            $input->during === null => PortalStepInput::rejected(PortalStepInput::INVALID_TIMES, 'Výběr nenese čitelný čas.'),
            default => $this->appointments->hold($actor, $appointment->job_id, $appointment->worker_user_id, $appointment->kind, [$input->during], $input->key),
        };
    }
}
