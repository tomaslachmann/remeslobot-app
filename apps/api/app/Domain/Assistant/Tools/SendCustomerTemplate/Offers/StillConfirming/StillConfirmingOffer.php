<?php

namespace App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\StillConfirming;

use App\Domain\Appointments\Side;
use App\Domain\Appointments\Waiting\StillConfirmingTemplate;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\AwaitingAppointment;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\TemplateOffer;

/**
 * „Pořád ověřuju, ozvu se do …“ z myšlení ({@see StillConfirmingTemplate}, oblast termínů, #227): termín, který si
 * zákazník podržel, čeká na řemeslníka. Tvrzení termínu musí být termín zákazníka subjektu tahu, který ještě nezačal,
 * čeká na řemeslníka a jeho lhůta na potvrzení neuplynula ({@see AwaitingAppointment}); lhůta jde do tvrzení jako
 * slíbený čas. Zpráva platí jen do lhůty (šablona) a z fronty se stáhne, když řemeslník termín mezitím potvrdí nebo
 * zamítne (`StillAwaitingRecheck`, #231).
 */
final readonly class StillConfirmingOffer implements TemplateOffer
{
    public const string NOT_WAITING = 'Termín %s není termín tohoto zákazníka, který čeká na řemeslníka a má lhůtu na potvrzení; nic neodešlo.';

    public function __construct(private AwaitingAppointment $appointments) {}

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
        $claim = $this->appointments->claim($id, $focus, Side::Tradesman);

        return $claim === null ? sprintf(self::NOT_WAITING, $id) : [$claim];
    }

    public function messageKey(array $ids, string $key): string
    {
        return $this->appointments->key($ids, $key, Side::Tradesman);
    }
}
