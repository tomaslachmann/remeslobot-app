<?php

namespace App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\ApologyTwoSlots;

use App\Domain\Appointments\Booking\AlternativeSlots;
use App\Domain\Appointments\Releases\ApologyNoSlotsTemplate;
use App\Domain\Appointments\Releases\ApologyTwoSlotsTemplate;
use App\Domain\Appointments\Templates\AlternativeTimes;
use App\Domain\Appointments\Templates\AppointmentTime;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\ReleasedAppointment;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\TemplateOffer;
use App\Domain\Company\Company;

/**
 * Omluva a dva jiné časy z myšlení ({@see ApologyTwoSlotsTemplate}, neutrální, #231 část 4): termín zákazníka nevyšel
 * ({@see ReleasedAppointment}) a Bára mu nabídne dva jiné volné časy. Model dá jen ID uvolněného termínu; oba časy
 * spočítá kód z kalendáře ({@see AlternativeSlots::instead()}), takže zákazník nedostane čas, který by tvrdil jen model.
 * Když dva jiné časy nejsou, nabídka odmítne a řekne modelu, ať pošle {@see ApologyNoSlotsTemplate}. Zpráva čeká na
 * okno firmy, proto jsou časy i v klíči a před odesláním se přeověří ({@see messageKey()}).
 */
final readonly class ApologyTwoSlotsOffer implements TemplateOffer
{
    public const string NO_SLOTS = 'Dva jiné volné časy pro termín %s v kalendáři nejsou; nic neodešlo. Pošli omluvu bez časů ('.ApologyNoSlotsTemplate::NAME.').';

    public function __construct(private ReleasedAppointment $appointments, private AlternativeSlots $slots) {}

    public function name(): string
    {
        return ApologyTwoSlotsTemplate::NAME;
    }

    public function description(): string
    {
        return 'omluva, že termín nakonec nevyjde, a dva jiné volné časy z kalendáře řemeslníka, ze kterých si zákazník vybere; po termínu, který řemeslník nepotvrdil do lhůty nebo který prohrál srážku (tvrzení appointment: uvolněný termín zákazníka, časy dopočítá kód)';
    }

    public function claimKinds(): array
    {
        return ['appointment'];
    }

    public function claims(array $ids, array $focus): array|string
    {
        $id = $ids['appointment'] ?? '';
        $appointment = $this->appointments->find($id, $focus);
        if (is_string($appointment)) {
            return $appointment;
        }
        $slots = $this->slots->instead($appointment);
        if (count($slots) < 2) {
            return sprintf(self::NO_SLOTS, $id);
        }
        $timezone = Company::current()->timezone;

        return [AlternativeTimes::in($timezone, $slots[0], $slots[1]), AppointmentTime::in($timezone, $appointment->startsAt())];
    }

    /**
     * Klíč nese i oba nabízené časy (review #1349 S2): zpráva může čekat na okno firmy a `SlotsStillFreeRecheck` ji před
     * odesláním stáhne, když některý z časů mezitím obsadili. Časy počítá stejný kalendář v témž volání jako tvrzení.
     */
    public function messageKey(array $ids, string $key): string
    {
        $appointment = $this->appointments->byId($ids);
        $slots = $appointment === null ? [] : $this->slots->instead($appointment);

        return $this->appointments->key($ids, $key, count($slots) < 2 ? [] : $slots);
    }
}
