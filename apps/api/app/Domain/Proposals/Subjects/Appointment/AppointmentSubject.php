<?php

namespace App\Domain\Proposals\Subjects\Appointment;

use App\Domain\Actions\AggregateLookup;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\AppointmentCustomer;
use App\Domain\Events\CueSubject;
use App\Domain\Proposals\Subjects\ProposalSubject;
use App\Domain\Rooms\RoomCustomer;

/**
 * Návrh k termínu (#27): otázka po lhůtě, srážka dvou podržení, oznámení o změně od zákazníka.
 * Podrobnosti (zákazník, čas) ukáže aplikace podle termínu.
 */
final readonly class AppointmentSubject implements ProposalSubject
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
     * TODO(#779): pravidlo „místnost zákazníka zakázky“ má i `JobCustomerRoom`; hromadná varianta patří tam.
     */
    public function roomIds(array $ids): array
    {
        $customers = AppointmentCustomer::ofAppointments($ids);
        $rooms = RoomCustomer::roomIdsOfPeople(array_values(array_unique($customers)));

        return array_filter(array_map(fn (string $customer) => $rooms[$customer] ?? null, $customers), is_string(...));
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
}
