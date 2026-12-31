<?php

namespace App\Domain\Appointments\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\Ceiling\ConcernsJob;
use App\Domain\Actions\ExpectsVersion;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Actions\Targets\Effect;
use App\Domain\Actions\Targets\HasTargets;
use App\Domain\Actions\Targets\Relation;
use App\Domain\Actions\Targets\Target;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\AppointmentCustomer;
use App\Domain\Appointments\AppointmentJob;
use App\Domain\Appointments\EndReason;
use App\Domain\Appointments\Internal\AppointmentAccess;
use App\Domain\Appointments\Internal\AppointmentStates;
use App\Domain\Appointments\Lifecycle\Command;
use App\Domain\Appointments\Lifecycle\Lifecycle;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Jobs\Job;
use App\Domain\Rooms\Outbound\TemplateAreas\Appointments\InAppointmentsArea;
use App\Support\Time\TimeRange;
use Carbon\CarbonImmutable;
use Closure;

/**
 * Řemeslník ruší termín a zákazník se to dozví zprávou (#1602, story #1597 UC-4; zakladatel 25. 11. 2026: „Karta bez
 * Face ID (Doporučeno)“): domluvený termín se zruší (`cancel`, {@see EndReason::Cancelled}), nabídka čekající na
 * zákazníka se uvolní (`release`, {@see EndReason::Released}). Je to tentýž přechod automatu jako {@see CancelAppointment}
 * a {@see ReleaseAppointment} za stranu řemeslníka; vlastní typ akce kvůli hranici, kterou ty dvě nemají: termín, který
 * už začal nebo proběhl, zrušit nejde (`appointment_started`, „zrušení je stav, nic se nemaže; proběhlý termín zrušit
 * nejde“). Termín, který mezitím skončil jinak (zákazník ho zrušil sám), vrátí `appointment_ended` s důvodem.
 *
 * Třída rizika jako u zrušení a uvolnění: na potvrzení, dokud řemeslník oblast nepovolí ({@see ConfirmUntilGranted}).
 * Bára ji bez povolení provede jen ze schválené karty se zprávou; zrušení omylu bez zprávy je
 * {@see CancelMistakenAppointment}. Verze je povinná: ruší se termín ve verzi, kterou karta ukázala. Patří do oblasti
 * termínů ({@see InAppointmentsArea}; zakladatel 8. 12. 2026: „Vše do termínů (Doporučeno)“): s platnou dohodou kartu
 * zrušení hned schválí dohoda (#1613 část C).
 */
final readonly class CancelForTradesman implements ConcernsCustomer, ConcernsJob, ConfirmUntilGranted, ExpectsVersion, HasTargets, InAppointmentsArea
{
    /** Termín už začal nebo proběhl. */
    public const string STARTED = 'appointment_started';

    /** Termín už je zrušený nebo uvolněný; důvod v `end_reason`. */
    public const string ENDED = 'appointment_ended';

    /** Příkaz automatu podle stavu termínu; jiný stav (čeká na řemeslníka) automat odmítne. */
    private const array COMMANDS = [AppointmentState::Agreed->value => Command::Cancel, AppointmentState::AwaitingCustomer->value => Command::Release];

    public function __construct(
        public string $appointmentId,
        public int $expectedVersion,
    ) {}

    public function customerId(): string
    {
        return AppointmentCustomer::ofAppointment($this->appointmentId);
    }

    public function jobId(): string
    {
        return AppointmentJob::ofAppointment($this->appointmentId);
    }

    /** Termín jen mění stav ve firmě; zprávu o něm zákazníkovi posílá jiný úkon. */
    public function effect(): Effect
    {
        return Effect::Internal;
    }

    /** Týká se zakázky, ke které termín patří; čte ji ze záznamu termínu. */
    public function targets(): array
    {
        return [new Target(Job::ref($this->jobId()), Relation::Subject)];
    }

    /**
     * @return array{appointment_id: string, state: string, version: int, starts_unix: int, ends_unix: int}
     *
     * @throws Rejection
     */
    public function handle(ActionContext $context): array
    {
        return self::end($context, $this->appointmentId, $this->expectedVersion);
    }

    /**
     * Jediné místo, kde strana řemeslníka termín ukončí (i omyl bez zprávy, {@see CancelMistakenAppointment}): pod zámkem,
     * proti verzi (`null` = bez ověření verze), s hranicí začátku. Skončený termín se hlásí dřív než konflikt verze, ať
     * Bára řekne, co s ním je, ne že se něco změnilo. `$allowed` je další hranice volající akce nad termínem pod zámkem
     * (až po stavu a začátku, ať odmítnutí říká pravdu v tomto pořadí). Výsledek nese čas termínu pro krok v deníku
     * (`starts_unix`, `ends_unix`).
     *
     * @param-immediately-invoked-callable  $allowed
     *
     * @param  (Closure(Appointment): void)|null  $allowed
     * @return array{appointment_id: string, state: string, version: int, starts_unix: int, ends_unix: int}
     *
     * @throws Rejection `appointment_ended`, `appointment_started`, `transition_not_allowed`, konflikt verze, odmítnutí `$allowed`
     */
    public static function end(ActionContext $context, string $appointmentId, ?int $version, ?Closure $allowed = null): array
    {
        [$appointment, $party] = AppointmentAccess::locked($context, $appointmentId, null);
        if (in_array($appointment->state, [AppointmentState::Cancelled, AppointmentState::Released], true)) {
            throw new Rejection(self::ENDED, 'Termín už skončil.', ['state' => $appointment->state->value, 'end_reason' => $appointment->end_reason?->value]);
        }
        if ($version !== null) {
            AggregateVersion::expect($appointment, $version);
        }
        if (self::started($appointment)) {
            throw new Rejection(self::STARTED, 'Termín už začal nebo proběhl, zrušit ho nejde.');
        }
        if ($allowed !== null) {
            $allowed($appointment);
        }
        $parts = $appointment->parts();
        $command = self::COMMANDS[$appointment->state->value] ?? Command::Cancel;
        $result = AppointmentStates::apply($context, $appointment, Lifecycle::transition($command, $appointment->state, $party->side($context->actor)));

        return [
            ...$result,
            'starts_unix' => $parts[0]->start->getTimestamp(),
            'ends_unix' => max([$parts[0]->end->getTimestamp(), ...array_map(fn (TimeRange $part) => $part->end->getTimestamp(), $parts)]),
        ];
    }

    /**
     * Jediná definice „termín už začal nebo proběhl“ pro zrušení řemeslníkem: začátek první části je teď nebo dřív.
     * Čte ji i nástroj, ať kartu na takový termín nezaloží.
     */
    public static function started(Appointment $appointment): bool
    {
        $parts = $appointment->parts();

        return $parts === [] || $parts[0]->start <= CarbonImmutable::now();
    }
}
