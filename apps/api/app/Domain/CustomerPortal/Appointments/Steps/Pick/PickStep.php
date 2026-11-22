<?php

namespace App\Domain\CustomerPortal\Appointments\Steps\Pick;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Appointments\Actions\HoldAppointment;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Appointments;
use App\Domain\Calendar\AppointmentState;
use App\Domain\CustomerPortal\Appointments\JobAppointments;
use App\Domain\CustomerPortal\Appointments\Steps\PortalStep;
use App\Domain\CustomerPortal\Appointments\Steps\PortalStepInput;
use App\Domain\CustomerPortal\Appointments\Steps\StepRejection;
use App\Support\Tenancy\CompanyContext;

/**
 * Po uvolnění vybraný čas: nová žádost k téže zakázce, u téhož pracovníka a stejného druhu, která
 * čeká na řemeslníka. Jen u uvolněného termínu a jen dokud zakázka nemá živý termín, stejně jako
 * na stránce ({@see JobAppointments}): jinak by šlo z jednoho uvolněného termínu založit žádostí
 * kolik chce (klíč volí klient).
 *
 * Dvojí odeslání téhož formuláře se přehraje dřív, než se živý termín ověří: první odeslání ho samo
 * založilo, takže by ho druhé jinak odmítlo. Přehrání bere hotový výsledek podržení pod týmž klíčem
 * ({@see Actions::completed()}), stejně jako nástroj podržení termínu (review #401, B1).
 */
final readonly class PickStep implements PortalStep
{
    /** Výběr času po uvolnění, když zakázka mezitím dostala živý termín. */
    public const string LIVE_APPOINTMENT = 'live_appointment';

    public function __construct(private Appointments $appointments, private Actions $actions) {}

    public function name(): string
    {
        return 'pick';
    }

    public function run(Actor $actor, Appointment $appointment, PortalStepInput $input): ?Result
    {
        if ($appointment->state !== AppointmentState::Released) {
            return null;
        }
        $replayed = $this->actions->completed($actor, HoldAppointment::class, $input->key);
        if ($replayed !== null) {
            return $replayed;
        }
        if (CompanyContext::run($appointment->company_id, fn (): bool => JobAppointments::hasLive($appointment->job_id))) {
            return StepRejection::of(self::LIVE_APPOINTMENT, 'Zakázka už má živý termín.');
        }

        return $input->during === null
            ? StepRejection::of(StepRejection::INVALID_TIMES, 'Výběr nenese čitelný čas.')
            : $this->appointments->hold($actor, $appointment->job_id, $appointment->worker_user_id, $appointment->kind, [$input->during], $input->key);
    }
}
