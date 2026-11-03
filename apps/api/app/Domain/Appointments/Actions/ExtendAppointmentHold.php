<?php

namespace App\Domain\Appointments\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Rejection;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Internal\AppointmentAccess;
use App\Domain\Appointments\Internal\AppointmentStates;
use App\Domain\Appointments\Lifecycle\Command;
use App\Domain\Appointments\Lifecycle\Lifecycle;
use Carbon\CarbonImmutable;

/**
 * Řemeslník odpověděl „Ještě počkat“ na otázku po lhůtě (zakladatel 3. 11. 2026, bod 7): lhůta
 * se jednou prodlouží o stejnou délku, nejpozději do začátku termínu. Po ní se termín uvolní sám
 * a řemeslník dostane oznámení; druhá otázka nepřijde. Že se délka měří od posledního nového
 * času do původní lhůty a přičítá k původní lhůtě, je moje rozhodnutí (implementace).
 */
final readonly class ExtendAppointmentHold implements Action
{
    public function __construct(
        public string $appointmentId,
        public ?int $expectedVersion = null,
    ) {}

    public function handle(ActionContext $context): array
    {
        [$appointment, $party] = AppointmentAccess::locked($context, $this->appointmentId, $this->expectedVersion);
        $transition = Lifecycle::transition(Command::Extend, $appointment->state, $party->side());
        if ($appointment->escalated_at === null || $appointment->hold_extended_at !== null) {
            throw new Rejection('extension_not_allowed', 'Lhůtu jde prodloužit jen jednou, po otázce „Uvolnit, nebo ještě počkat?“.');
        }
        $appointment->fill(['hold_expires_at' => self::extended($appointment), 'hold_extended_at' => CarbonImmutable::now()]);

        return AppointmentStates::apply($context, $appointment, $transition) + ['hold_expires_at' => $appointment->hold_expires_at?->toIso8601String()];
    }

    private static function extended(Appointment $appointment): CarbonImmutable
    {
        $expires = $appointment->hold_expires_at ?? CarbonImmutable::now();
        $length = (int) ($appointment->hold_started_at ?? $expires)->diffInSeconds($expires);

        return min($expires->addSeconds($length), $appointment->startsAt());
    }
}
