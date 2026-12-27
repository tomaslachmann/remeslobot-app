<?php

namespace App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\ConfirmReminder;

use App\Domain\Appointments\Reminders\ReminderTemplate;
use App\Domain\Appointments\Side;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\AwaitingAppointment;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\SubjectAppointment;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\TemplateOffer;

/**
 * Připomínka termínu, který čeká na potvrzení zákazníkem ({@see ReminderTemplate}, oblast termínů, #231): dřív ji posílal
 * konzument na `appointment.hold_expiring`, teď o ní rozhoduje myšlení. Tvrzení termínu musí být termín zákazníka
 * subjektu tahu, který ještě nezačal, čeká na zákazníka a jeho lhůta neuplynula ({@see AwaitingAppointment}); zpráva
 * platí do lhůty (šablona) a z fronty se stáhne, když zákazník mezitím termín potvrdí nebo se uvolní.
 */
final readonly class ConfirmReminderOffer implements TemplateOffer
{
    public const string NOT_AWAITING = 'Termín %s není termín tohoto zákazníka, který čeká na jeho potvrzení a má lhůtu; nic neodešlo.';

    public function __construct(private AwaitingAppointment $appointments) {}

    public function name(): string
    {
        return ReminderTemplate::NAME;
    }

    public function description(): string
    {
        return 'připomínka termínu, který čeká na potvrzení zákazníkem, než mu vyprší lhůta (tvrzení appointment: termín zákazníka čekající na jeho potvrzení)';
    }

    public function claimKinds(): array
    {
        return ['appointment'];
    }

    public function claims(array $ids, array $focus): array|string
    {
        $id = $ids['appointment'] ?? '';
        $claim = $this->appointments->claim($id, $focus, Side::Customer);

        return $claim === null ? sprintf(self::NOT_AWAITING, $id) : [$claim];
    }

    public function jobId(array $ids): ?string
    {
        return SubjectAppointment::jobId($ids);
    }

    public function messageKey(array $ids, string $key): string
    {
        return $this->appointments->key($ids, $key, Side::Customer);
    }
}
