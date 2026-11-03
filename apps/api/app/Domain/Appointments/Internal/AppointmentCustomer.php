<?php

namespace App\Domain\Appointments\Internal;

use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Appointments\Appointment;
use App\Domain\Jobs\Job;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Zákazník, kterého se akce termínu týká ({@see ConcernsCustomer}): zákazník zakázky, načtený ve
 * firmě akce. Termín ani zakázku jiné firmy nenajde (404, jako akce sama).
 */
final class AppointmentCustomer
{
    /** @throws ModelNotFoundException */
    public static function ofAppointment(string $appointmentId): string
    {
        return self::ofJob(AggregateLookup::find(Appointment::class, $appointmentId)->job_id);
    }

    /** @throws ModelNotFoundException */
    public static function ofJob(string $jobId): string
    {
        return AggregateLookup::find(Job::class, $jobId)->customer_person_id;
    }
}
