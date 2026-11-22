<?php

namespace App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\ApologyNoSlots;

use App\Domain\Appointments\Releases\ApologyNoSlotsTemplate;
use App\Domain\Appointments\Templates\AppointmentTime;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\ReleasedAppointment;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\TemplateOffer;
use App\Domain\Company\Company;

/**
 * Omluva bez jiných časů z myšlení ({@see ApologyNoSlotsTemplate}, neutrální, #231 část 4): termín zákazníka nevyšel
 * ({@see ReleasedAppointment}) a dva jiné volné časy kalendář nemá. Jiný čas zákazníkovi domluví řemeslník; na ten se ho
 * myšlení zeptá. Že časy opravdu nejsou, nabídka nehlídá: kdy se hodí která omluva, posoudí model (`apology_two_slots`
 * bez dvou časů odmítne sama).
 */
final readonly class ApologyNoSlotsOffer implements TemplateOffer
{
    public function __construct(private ReleasedAppointment $appointments) {}

    public function name(): string
    {
        return ApologyNoSlotsTemplate::NAME;
    }

    public function description(): string
    {
        return 'omluva, že termín nakonec nevyjde a řemeslník se ozve s jiným časem, bez nabídky času; když dva jiné volné časy pro apology_two_slots nejsou (tvrzení appointment: uvolněný termín zákazníka)';
    }

    public function claimKinds(): array
    {
        return ['appointment'];
    }

    public function claims(array $ids, array $focus): array|string
    {
        $appointment = $this->appointments->find($ids['appointment'] ?? '', $focus);

        return is_string($appointment) ? $appointment : [AppointmentTime::in(Company::current()->timezone, $appointment->startsAt())];
    }

    public function messageKey(array $ids, string $key): string
    {
        return $this->appointments->key($ids, $key);
    }
}
