<?php

namespace App\Domain\Assistant\Tools\SendCustomerTemplate\Offers;

use App\Domain\Appointments\Side;
use App\Domain\Appointments\Templates\AppointmentMessageKey;
use App\Domain\Appointments\Templates\AppointmentTime;
use App\Domain\Assistant\Context\Dossier\Subjects\DossierSubject;
use App\Domain\Company\Company;
use Carbon\CarbonImmutable;

/**
 * Termín zákazníka subjektu tahu, který čeká na jednu ze stran a jeho lhůta na potvrzení ještě neuplynula, pro šablony,
 * které o takovém termínu mluví (připomínka potvrzení zákazníkovi, „pořád ověřuju“, #231). Tvrzení nese začátek i lhůtu;
 * klíč zprávy nese termín a stranu, na kterou čeká, ať zprávu z fronty stáhne `StillAwaitingRecheck`, když termín na tu
 * stranu přestane čekat. Čte ve firmě z `CompanyContext::run()` volajícího.
 *
 * @phpstan-import-type Focus from DossierSubject
 */
final readonly class AwaitingAppointment
{
    public function __construct(private SubjectAppointment $appointments) {}

    /**
     * Tvrzení termínu `$id`, který čeká na stranu `$side`, nebo `null`, když termín zákazníka takový není.
     *
     * @param  Focus  $focus
     */
    public function claim(string $id, array $focus, Side $side): ?AppointmentTime
    {
        $appointment = $this->appointments->find($id, $focus);
        $confirmBy = $appointment?->hold_expires_at;
        if ($appointment === null || $appointment->state !== $side->awaiting() || $confirmBy === null || $confirmBy <= CarbonImmutable::now()) {
            return null;
        }

        return AppointmentTime::in(Company::current()->timezone, $appointment->startsAt(), $confirmBy);
    }

    /**
     * Klíč zprávy k termínu z `$ids` pod klíčem volání `$key`.
     *
     * @param  array<string, string>  $ids
     */
    public static function key(array $ids, string $key, Side $side): string
    {
        return AppointmentMessageKey::awaiting($key, $ids['appointment'] ?? '', $side);
    }
}
