<?php

namespace App\Domain\Appointments\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\ExpectsVersion;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Actions\Risk\WithoutArea;
use App\Domain\Appointments\AppointmentCustomer;
use App\Domain\Appointments\Booking\HoldDeadline;
use App\Domain\Appointments\Internal\AppointmentAccess;
use App\Domain\Appointments\Internal\AppointmentStates;
use App\Domain\Appointments\Lifecycle\Command;
use App\Domain\Appointments\Lifecycle\Lifecycle;
use Carbon\CarbonImmutable;

/**
 * Řemeslník odpověděl „Ještě počkat“ na otázku po lhůtě (zakladatel 3. 11. 2026, bod 7): lhůta
 * se jednou prodlouží, nejpozději do začátku termínu. Po ní se termín uvolní sám a řemeslník
 * dostane oznámení (dá mu ho myšlení, kód jen za podnět, který stráž zahodí nebo sloučí do porady,
 * #231); druhá otázka nepřijde.
 *
 * Délka je dočasná do myšlení Báry: zakladatel chce délku variabilní a připomínání oběma
 * stranám (review #185, kolo 2), to převezme ticket proaktivity. Do té doby platí moje
 * rozhodnutí (manažer): nová lhůta je 12:00 dalšího pracovního dne od odpovědi, nejpozději začátek
 * termínu. Když termín už začal, není co prodloužit (`extension_not_allowed`).
 */
final readonly class ExtendAppointmentHold implements ConcernsCustomer, ConfirmUntilGranted, ExpectsVersion, WithoutArea
{
    public function __construct(
        public string $appointmentId,
        public ?int $expectedVersion = null,
    ) {}

    public function customerId(): string
    {
        return AppointmentCustomer::ofAppointment($this->appointmentId);
    }

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        [$appointment, $party] = AppointmentAccess::locked($context, $this->appointmentId, $this->expectedVersion);
        $transition = Lifecycle::transition(Command::Extend, $appointment->state, $party->side($context->actor));
        $now = CarbonImmutable::now();
        if ($appointment->escalated_at === null || $appointment->hold_extended_at !== null) {
            throw new Rejection('extension_not_allowed', 'Lhůtu jde prodloužit jen jednou, po otázce „Uvolnit, nebo ještě počkat?“.');
        }
        $deadline = min(app(HoldDeadline::class)->regular($now), $appointment->startsAt());
        if ($deadline <= $now) {
            throw new Rejection('extension_not_allowed', 'Termín už začal, lhůtu prodloužit nejde. Uvolni ho, nebo ho potvrdí zákazník.');
        }
        $appointment->fill(['hold_expires_at' => $deadline, 'hold_extended_at' => $now]);

        return AppointmentStates::apply($context, $appointment, $transition) + ['hold_expires_at' => $deadline->toIso8601String()];
    }
}
