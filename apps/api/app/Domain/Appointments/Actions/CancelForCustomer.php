<?php

namespace App\Domain\Appointments\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\ExpectsVersion;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\RequestUntilGranted\RequestUntilGranted;
use App\Domain\Actions\Risk\WithoutArea;
use App\Domain\Appointments\AppointmentCustomer;
use App\Domain\Appointments\EndReason;
use App\Domain\Appointments\Internal\AppointmentAccess;
use App\Domain\Appointments\Internal\AppointmentStates;

/**
 * Zákazník v rozhovoru ruší svůj domluvený termín („ruším to“) a parťák ho za stranu zákazníka zruší (#1605, zakladatel
 * 25. 11. 2026: „Vyřídí sama (Doporučeno)“, popis volby: „zrušení provede“). Je to totéž zrušení jako {@see CancelAppointment}
 * zákazníka přes odkaz: stejný přechod automatu a stejný důvod {@see EndReason::Cancelled}, jen ho za zákazníka předá parťák
 * ({@see AppointmentStates::cancelForCustomer()}). Čekající přesun termínu se pak uvolní s ním (`OrphanedReschedules`).
 *
 * Vlastní typ akce kvůli třídě rizika (ADR 0041, statická na typu): zrušení je pro parťáka „na potvrzení, dokud řemeslník
 * oblast nepovolí“, tady ale rozhoduje zákazník o svém termínu a zakladatel rozhodl, že ho Bára vyřídí sama. Proto
 * {@see RequestUntilGranted} jako u {@see WithdrawHeldTime}: v rozhovoru se zákazníkem se provede rovnou, s povolením oblasti
 * proveď a oznam. Verze je povinná: zruší se jen termín ve verzi, kterou volající ověřil.
 */
final readonly class CancelForCustomer implements ConcernsCustomer, ExpectsVersion, RequestUntilGranted, WithoutArea
{
    /** Termín není domluvený, nebo za zákazníka nejedná strana zákazníka ({@see AppointmentStates::cancelForCustomer()}). */
    public const string NOT_AGREED = 'not_agreed_appointment';

    public function __construct(
        public string $appointmentId,
        public int $expectedVersion,
    ) {}

    public function customerId(): string
    {
        return AppointmentCustomer::ofAppointment($this->appointmentId);
    }

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        [$appointment] = AppointmentAccess::locked($context, $this->appointmentId, $this->expectedVersion);

        return AppointmentStates::cancelForCustomer($context, $appointment);
    }
}
