<?php

namespace App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\TomorrowConfirm;

use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\DayBefore\TomorrowConfirmTemplate;
use App\Domain\Appointments\Templates\AppointmentMessageKey;
use App\Domain\Appointments\Templates\AppointmentTime;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\SubjectAppointment;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\TemplateOffer;
use App\Domain\Company\Company;

/**
 * Připomenutí domluveného termínu z myšlení ({@see TomorrowConfirmTemplate}, #227). Nesmí nést nic nového, proto
 * tvrzení termínu musí být termín, který platí jako domluvený ({@see Appointment::standsAgreed()}), ještě nezačal a
 * patří zákazníkovi subjektu tahu. Termín čekající na jednu ze stran, uvolněný nebo cizí šablonu nepustí. Zpráva může
 * čekat ve frontě (tiché hodiny, okno na vrácení), proto klíč zprávy nese ID termínu ({@see messageKey()}) a přeověření
 * před odesláním ji zastaví, když termín mezitím přestal platit (review #1261 B1).
 */
final readonly class TomorrowConfirmOffer implements TemplateOffer
{
    public const string NOT_AGREED = 'Termín %s není domluvený termín tohoto zákazníka, který ještě nezačal. Připomenout jde jen domluvený termín; nic neodešlo.';

    public function __construct(private SubjectAppointment $appointments) {}

    public function name(): string
    {
        return TomorrowConfirmTemplate::NAME;
    }

    public function description(): string
    {
        return 'připomenutí domluveného termínu, zákazník se dozví den a čas a že s ním počítáme (tvrzení appointment: domluvený termín zákazníka)';
    }

    public function claimKinds(): array
    {
        return ['appointment'];
    }

    public function claims(array $ids, array $focus): array|string
    {
        $id = $ids['appointment'] ?? '';
        $appointment = $this->appointments->find($id, $focus);
        if ($appointment === null || ! $appointment->standsAgreed()) {
            return sprintf(self::NOT_AGREED, $id);
        }

        return [AppointmentTime::in(Company::current()->timezone, $appointment->startsAt())];
    }

    public function jobId(array $ids): ?string
    {
        return SubjectAppointment::jobId($ids);
    }

    public function messageKey(array $ids, string $key): string
    {
        return AppointmentMessageKey::of($key, $ids['appointment'] ?? '');
    }
}
