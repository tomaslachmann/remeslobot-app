<?php

namespace App\Domain\Proposals\Subjects\Appointment;

use App\Domain\Actions\AggregateLookup;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\AppointmentCustomer;
use App\Domain\Events\CueSubject;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobCustomerRoom;
use App\Domain\Proposals\Subjects\SubjectsOfPersons;

/**
 * Návrh k termínu (#27): otázka po lhůtě, srážka dvou podržení, oznámení o změně od zákazníka nebo systému
 * (kód ho zakládá jen za podnět, který stráž zahodí nebo sloučí do porady, `SkippedChangeNotice`; jinak oznámení
 * dá myšlení nad místností, #231). Podrobnosti (zákazník, čas) ukáže aplikace podle termínu.
 */
final readonly class AppointmentSubject implements SubjectsOfPersons
{
    public const string NAME = 'appointment';

    public function name(): string
    {
        return self::NAME;
    }

    public function assertExists(string $id): void
    {
        AggregateLookup::find(Appointment::class, $id);
    }

    public function customerId(string $id): string
    {
        return AppointmentCustomer::ofAppointment($id);
    }

    /**
     * Místnost zákazníka zakázky termínu; zákazník, který ještě nepsal, ji nemá (rozhodnutí manažera k #547).
     */
    public function roomIds(array $ids): array
    {
        return JobCustomerRoom::ofCustomers(AppointmentCustomer::ofAppointments($ids));
    }

    public function ownedBySubjectUser(): bool
    {
        return false;
    }

    /** K termínu budí místnost zákazníka už událost termínu (`appointment.*`), návrh nad termínem podnět nezakládá. */
    public function cueSubject(string $id): ?CueSubject
    {
        return null;
    }

    public function mergedIds(string $id): array
    {
        return [$id];
    }

    /** Termíny zakázek, jejichž zákazníkem člověk je. */
    public function idsOfPersons(array $personIds): array
    {
        $jobs = Job::query()->whereIn('customer_person_id', $personIds)->select('id');

        return array_values(Appointment::query()->whereIn('job_id', $jobs)->orderBy('id')->get(['id'])->map(fn (Appointment $appointment): string => $appointment->id)->all());
    }
}
