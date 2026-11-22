<?php

namespace App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\StillConfirming;

use App\Domain\Appointments\Templates\AppointmentTime;
use App\Domain\Appointments\Waiting\StillConfirmingTemplate;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\SubjectAppointment;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\TemplateOffer;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Company\Company;
use Carbon\CarbonImmutable;

/**
 * „Pořád ověřuju, ozvu se do …“ z myšlení ({@see StillConfirmingTemplate}, oblast termínů, #227): termín, který si
 * zákazník podržel, čeká na řemeslníka. Tvrzení termínu musí být termín zákazníka subjektu tahu, který ještě nezačal,
 * čeká na řemeslníka a jeho lhůta na potvrzení neuplynula; lhůta jde do tvrzení jako slíbený čas. Zpráva platí jen do
 * lhůty (šablona), klíč zprávy je klíč volání: přeověření domluveného termínu (`StillAgreedRecheck`) by ji zastavilo.
 *
 * TODO(#231): zpráva, která čeká ve frontě (tiché hodiny), se před odesláním neověří proti stavu termínu: když ho
 * řemeslník mezitím potvrdí nebo zamítne, zákazník „ještě ověřuju“ dostane i tak; kdy šablonu poslat, rozhoduje #231.
 */
final readonly class StillConfirmingOffer implements TemplateOffer
{
    public const string NOT_WAITING = 'Termín %s není termín tohoto zákazníka, který čeká na řemeslníka a má lhůtu na potvrzení; nic neodešlo.';

    public function __construct(private SubjectAppointment $appointments) {}

    public function name(): string
    {
        return StillConfirmingTemplate::NAME;
    }

    public function description(): string
    {
        return 'zákazníkovi, který si podržel termín, že ho pořád ověřuješ s řemeslníkem a ozveš se do lhůty na potvrzení (tvrzení appointment: termín zákazníka čekající na řemeslníka)';
    }

    public function claimKinds(): array
    {
        return ['appointment'];
    }

    public function claims(array $ids, array $focus): array|string
    {
        $id = $ids['appointment'] ?? '';
        $appointment = $this->appointments->find($id, $focus);
        $confirmBy = $appointment?->hold_expires_at;
        if ($appointment === null || $appointment->state !== AppointmentState::AwaitingTradesman || $confirmBy === null || $confirmBy <= CarbonImmutable::now()) {
            return sprintf(self::NOT_WAITING, $id);
        }

        return [AppointmentTime::in(Company::current()->timezone, $appointment->startsAt(), $confirmBy)];
    }

    public function messageKey(array $ids, string $key): string
    {
        return $key;
    }
}
