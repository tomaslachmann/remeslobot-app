<?php

namespace App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\StillConfirming;

use App\Domain\Appointments\Side;
use App\Domain\Appointments\Templates\AppointmentTime;
use App\Domain\Appointments\Waiting\StillConfirmingTemplate;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\AwaitingAppointment;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\SubjectAppointment;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\TemplateOffer;
use App\Domain\Company\Company;
use App\Domain\Rooms\Outbound\QuietHours;
use App\Domain\Rooms\Outbound\Windows\MessageWindows;

/**
 * „Pořád ověřuju, ozvu se do …“ z myšlení ({@see StillConfirmingTemplate}, oblast termínů, #227): termín, který si
 * zákazník podržel, čeká na řemeslníka. Tvrzení termínu musí být termín zákazníka subjektu tahu, který ještě nezačal,
 * čeká na řemeslníka a jeho lhůta na potvrzení neuplynula ({@see AwaitingAppointment}); lhůta jde do tvrzení jako
 * slíbený čas, jen když v tu chvíli smí zpráva zákazníkovi odejít ({@see self::keepable()}). Zpráva se slibem platí jen
 * do lhůty (šablona) a každá se z fronty stáhne, když termín na řemeslníka mezitím přestane čekat (`StillAwaitingRecheck`, #231).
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

        return $claim === null ? sprintf(self::NOT_WAITING, $id) : [self::keepable($claim)];
    }

    public function jobId(array $ids): ?string
    {
        return SubjectAppointment::jobId($ids);
    }

    public function messageKey(array $ids, string $key): string
    {
        return $this->appointments->key($ids, $key, Side::Tradesman);
    }

    /**
     * Tvrzení, jehož slib Bára dodrží (review #2418 S1): po lhůtě se zákazníkovi ozve, jen když je v tu chvíli otevřené
     * okno firmy. Lhůta mimo okno (18:00 večer před termínem, víkend) jde bez času: „ozvu se vám, jakmile to bude jisté“.
     * Okno i hodiny se berou z kontejneru až při volání, drží scoped svátky (`TurnToolsGraphTest`).
     */
    private static function keepable(AppointmentTime $time): AppointmentTime
    {
        $confirmBy = $time->confirmBy;
        if ($confirmBy === null) {
            return $time;
        }
        $company = Company::current();
        $window = app(MessageWindows::class)->get((new StillConfirmingTemplate)->sendWindow())->of($company);
        $opensAt = app(QuietHours::class)->opensAt($company, $confirmBy, $window);

        return $opensAt?->equalTo($confirmBy) === true ? $time : AppointmentTime::in($time->timezone(), $time->startsAt);
    }
}
