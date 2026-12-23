<?php

namespace App\Domain\Appointments\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\ExpectsVersion;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Actions\Risk\WithoutArea;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\AppointmentCustomer;
use App\Domain\Appointments\Booking\AppointmentTimes;
use App\Domain\Appointments\Booking\HoldDeadline;
use App\Domain\Appointments\Internal\AppointmentAccess;
use App\Domain\Appointments\Internal\AppointmentStates;
use App\Domain\Appointments\Lifecycle\Command;
use App\Domain\Appointments\Lifecycle\Lifecycle;
use App\Domain\Company\Company;
use Carbon\CarbonImmutable;

/**
 * Řemeslník odpověděl „Ještě počkat“ na otázku po lhůtě (zakladatel 3. 11. 2026, bod 7): lhůta
 * se jednou prodlouží. Po ní se termín uvolní sám a řemeslník
 * dostane oznámení (dá mu ho myšlení, kód jen za podnět, který stráž zahodí nebo sloučí do porady,
 * #231); druhá otázka nepřijde.
 *
 * Délka je dočasná do myšlení Báry: zakladatel chce délku variabilní a připomínání oběma
 * stranám (review #185, kolo 2), to převezme ticket proaktivity. Do té doby je nová lhůta stejná, jakou by teď dostala
 * nabídka toho času (zakladatel 23. 12. 2026 výběrem: „Ano, stejná definice (Doporučeno)“): {@see HoldDeadline::confirmBy()}
 * a stropy začátkem termínu a původního termínu ({@see AppointmentTimes::expiry()}). Ta definice dává vždy čas po odpovědi,
 * dokud nezačal termín ani termín, který přesouvá; pak už není kam prodloužit (`extension_not_allowed`).
 *
 * Důvody odmítnutí jsou věcné věty bez pokynu: po neprovedeném schválení je řemeslník i Bára slyší jako výsledek
 * jeho rozhodnutí („Schváleno, ale nešlo to: …“, #780), a co dál, rozhodne Bára z faktu.
 */
final readonly class ExtendAppointmentHold implements ConcernsCustomer, ConfirmUntilGranted, ExpectsVersion, WithoutArea
{
    /** Otázka „Uvolnit, nebo ještě počkat?“ ještě nepřišla. */
    public const string NOT_ASKED = 'Lhůtu termínu jde prodloužit až po otázce, jestli termín uvolnit, nebo ještě počkat.';

    /** Lhůta se prodlužuje jen jednou. */
    public const string ALREADY_EXTENDED = 'Lhůta termínu už jednou prodloužená byla, podruhé to nejde.';

    /** Termín už začal. */
    public const string STARTED = 'Termín už začal, lhůtu prodloužit nejde.';

    /** Přesun: začal termín, který přesouvá, a tím skončila i nejzazší lhůta na potvrzení přesunu. */
    public const string ORIGINAL_STARTED = 'Původní termín už začal, lhůtu na potvrzení přesunu prodloužit nejde.';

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
            throw new Rejection('extension_not_allowed', $appointment->escalated_at === null ? self::NOT_ASKED : self::ALREADY_EXTENDED);
        }
        $times = AppointmentTimes::of($appointment->parts(), Company::current()->timezone);
        $original = $appointment->replaces_appointment_id === null ? null : AggregateLookup::find(Appointment::class, $appointment->replaces_appointment_id);
        $deadline = $times->expiry(app(HoldDeadline::class)->confirmBy($times, $now), $original?->startsAt());
        if ($deadline <= $now) {
            throw new Rejection('extension_not_allowed', $appointment->startsAt() <= $now ? self::STARTED : self::ORIGINAL_STARTED);
        }
        $appointment->fill(['hold_expires_at' => $deadline, 'hold_extended_at' => $now]);

        return AppointmentStates::apply($context, $appointment, $transition) + ['hold_expires_at' => $deadline->toIso8601String()];
    }
}
