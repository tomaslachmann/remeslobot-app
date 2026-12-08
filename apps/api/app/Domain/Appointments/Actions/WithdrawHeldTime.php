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
 * Zákazník v rozhovoru odvolal svou čekající žádost o termín („tak už nic“) a parťák ji za stranu zákazníka stáhne (#1210,
 * zakladatel 18. 11. 2026: „Bára uvolní a řekne to (Recommended)“: „Termín sama uvolní, kartu stáhne a řemeslníkovi to
 * řekne jednou větou. Je to přání zákazníka o jeho vlastním termínu, nic neslibuje.“). Je to totéž stažení jako
 * {@see CancelAppointment} zákazníka přes odkaz: stejný přechod automatu a stejný důvod {@see EndReason::Withdrawn}, jen ho
 * za zákazníka předá parťák ({@see AppointmentStates::withdrawForCustomer()}). Domluvený termín takhle zrušit nejde: ruší se
 * podle dosavadních pravidel.
 *
 * Vlastní typ akce kvůli třídě rizika (ADR 0041, statická na typu): zrušení termínu je pro parťáka „na potvrzení, dokud
 * řemeslník oblast nepovolí“, tady ale nic neslibuje a o vlastní žádosti rozhoduje zákazník. Proto
 * {@see RequestUntilGranted} jako u {@see AcceptOfferedTime}: v rozhovoru se zákazníkem se provede rovnou, s povolením
 * oblasti proveď a oznam. Verze je povinná: stáhne se jen termín ve verzi, kterou volající ověřil.
 */
final readonly class WithdrawHeldTime implements ConcernsCustomer, ExpectsVersion, RequestUntilGranted, WithoutArea
{
    /** Termín nečeká na řemeslníka, nebo za zákazníka nejedná strana zákazníka ({@see AppointmentStates::withdrawForCustomer()}). */
    public const string NOT_PENDING = 'not_pending_request';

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

        return AppointmentStates::withdrawForCustomer($context, $appointment);
    }
}
