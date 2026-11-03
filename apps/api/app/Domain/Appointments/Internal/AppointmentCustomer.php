<?php

namespace App\Domain\Appointments\Internal;

use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Appointments\Appointment;
use App\Domain\Jobs\JobCustomer;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Zákazník, kterého se akce termínu týká ({@see ConcernsCustomer}): zákazník zakázky termínu
 * ({@see JobCustomer}), načtený ve firmě akce. Termín ani zakázku jiné firmy nenajde (404, jako
 * akce sama).
 */
final class AppointmentCustomer
{
    /** @throws ModelNotFoundException */
    public static function ofAppointment(string $appointmentId): string
    {
        return JobCustomer::of(AggregateLookup::find(Appointment::class, $appointmentId)->job_id);
    }
}
