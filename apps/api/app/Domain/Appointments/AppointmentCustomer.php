<?php

namespace App\Domain\Appointments;

use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Jobs\JobCustomer;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * Zákazník, kterého se akce termínu týká ({@see ConcernsCustomer}): zákazník zakázky termínu
 * ({@see JobCustomer}), načtený ve firmě akce; i pro kroky nad návrhem k termínu. Termín ani
 * zakázku jiné firmy nenajde (404, jako akce sama).
 */
final class AppointmentCustomer
{
    /** @throws ModelNotFoundException */
    public static function ofAppointment(string $appointmentId): string
    {
        return JobCustomer::of(AggregateLookup::find(Appointment::class, $appointmentId)->job_id);
    }

    /**
     * Zákazníci termínů `$ids` jedním dotazem pro výpis. Termín, který ve firmě není, chybí.
     *
     * @param  list<string>  $ids  malými písmeny, jak je vrací databáze
     * @return array<string, string> ID člověka podle ID termínu
     */
    public static function ofAppointments(array $ids): array
    {
        /** @var array<string, string> */
        return DB::table('appointments as a')->join('jobs as j', 'j.id', '=', 'a.job_id')
            ->whereIn('a.id', $ids)
            ->pluck('j.customer_person_id', 'a.id')->all();
    }
}
