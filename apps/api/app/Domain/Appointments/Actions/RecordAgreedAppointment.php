<?php

namespace App\Domain\Appointments\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Actor;
use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\Ceiling\ConcernsJob;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\FreeForUser\FreeForUser;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Booking\CollisionGuard;
use App\Domain\Appointments\Booking\OfferedTimes;
use App\Domain\Appointments\Booking\OpenJob;
use App\Domain\Appointments\Confirmations\AgreedOutsideApp;
use App\Domain\Appointments\Internal\AppointmentAccess;
use App\Domain\Appointments\Internal\AppointmentRecords;
use App\Domain\Appointments\Internal\AppointmentStates;
use App\Domain\Appointments\Lifecycle\Command;
use App\Domain\Appointments\Lifecycle\Lifecycle;
use App\Domain\Appointments\Parties\Parties;
use App\Domain\Appointments\Parties\Party;
use App\Domain\Appointments\Proposer;
use App\Domain\Calendar\AppointmentKind;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobCustomer;
use App\Support\Time\TimeRange;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use LogicException;

/**
 * Zapíše termín, který řemeslník domluvil se zákazníkem mimo aplikaci (po telefonu, osobně), rovnou jako domluvený
 * (#1598; zakladatel 25. 11. 2026: „Sama na výslovný pokyn (Doporučeno)“, zapíše hned a v deníku zůstane krok, který
 * jde vrátit). Zákazník nic nedostane: událost nese `agreed_outside_app` ({@see AgreedOutsideApp}).
 *
 * Jen strana řemeslníka: řemeslník sám, nebo Bára na jeho výslovný pokyn ({@see Actor::assistantFor()}), takže
 * volná za uživatele ({@see FreeForUser}). Zákazník ani Bára v jeho rozhovoru tudy nejdou, ani s povolením oblasti
 * (`CustomerNever` u brány a {@see self::TRADESMAN_ONLY} tady pro aktéra bez brány).
 *
 * Dvě podoby vstupu, právě jedna: nový čas (`kind` a `during`), nebo `appointmentId` termínu téže zakázky, který čeká na
 * zákazníka (čas mu nabídl řemeslník nebo Bára a zákazník kývl mimo aplikaci; rozhodnutí orchestrátora z review #1773
 * S1). Nový termín patří členovi, který mluví (řemeslník, za kterého jedná i Bára); čas určuje on a z kalendáře se
 * nemezí. Vznikne jako nabídka řemeslníka ({@see AppointmentRecords::create()}). Oba pak v téže transakci domluví řádek
 * automatu `record_agreed`, který uklidí lhůtu a připomínky čekání jako každý přechod. Čas domluveného termínu odmítne
 * databáze (`time_taken`), čas jiného čekajícího termínu {@see CollisionGuard::refuse()} (`collides_with_hold`):
 * srážku tenhle zápis nerozhoduje.
 */
final readonly class RecordAgreedAppointment implements Action, ConcernsCustomer, ConcernsJob, CustomerNever, FreeForUser
{
    public const string TRADESMAN_ONLY = 'tradesman_side_only';

    public const string TIME_OR_OFFERED = 'time_or_offered_appointment';

    /**
     * @param  list<TimeRange>  $during  části nového termínu, u zaměření jedna
     * @param  string|null  $appointmentId  termín zakázky čekající na zákazníka, místo nového času
     */
    public function __construct(
        public string $jobId,
        public ?AppointmentKind $kind = null,
        public array $during = [],
        public ?string $appointmentId = null,
    ) {}

    public function customerId(): string
    {
        return JobCustomer::of($this->jobId);
    }

    public function jobId(): string
    {
        return $this->jobId;
    }

    /**
     * @return array{appointment_id: string, state: string, version: int, starts_unix: int, ends_unix: int}
     *
     * @throws Rejection `tradesman_side_only`, `time_or_offered_appointment`, `job_closed`, `invalid_times`,
     *                   `transition_not_allowed`, `collides_with_hold`, `time_taken`
     */
    public function handle(ActionContext $context): array
    {
        $worker = $context->actor->id;
        if (! $context->actor->actsForUser() || $worker === null) {
            throw new Rejection(self::TRADESMAN_ONLY, 'Termín domluvený mimo aplikaci zapisuje jen řemeslník, nebo Bára na jeho pokyn.');
        }
        $party = app(Parties::class)->of($context->actor);
        [$appointment, $ranges] = match (true) {
            $this->appointmentId === null && $this->kind !== null && $this->during !== [] => $this->created($context, $party, $worker, $this->kind),
            $this->appointmentId !== null && $this->kind === null && $this->during === [] => $this->offered($context, $this->appointmentId),
            default => throw new Rejection(self::TIME_OR_OFFERED, 'Zapisuje se buď nový čas (druh a části), nebo nabídnutý termín, ne obojí ani nic.'),
        };

        $result = AppointmentStates::apply($context, $appointment, Lifecycle::transition(Command::RecordAgreed, $appointment->state, $party->side($context->actor)));
        // Po zápisu stavu pod zámkem pracovníka, stejně jako u potvrzení: souběžný termín téhož času uvidí.
        app(CollisionGuard::class)->refuse($appointment);
        $starts = array_map(fn (TimeRange $range) => $range->start->getTimestamp(), $ranges);
        $ends = array_map(fn (TimeRange $range) => $range->end->getTimestamp(), $ranges);

        // Čas pro krok v deníku (`AgreedAppointmentStep`), který vidí jen výsledek příkazu.
        return [...$result, 'starts_unix' => min($starts), 'ends_unix' => max($ends)];
    }

    /**
     * Nový termín jako nabídka řemeslníka, čeká na zákazníka.
     *
     * @return array{Appointment, non-empty-list<TimeRange>}
     *
     * @throws Rejection
     */
    private function created(ActionContext $context, Party $party, string $worker, AppointmentKind $kind): array
    {
        $job = AggregateLookup::find(Job::class, $this->jobId);
        $party->authorize($context->actor, $job);
        app(OpenJob::class)->require($job);
        [$times, $deadline] = app(OfferedTimes::class)->check($party, $worker, $kind, $this->during, awaitsConfirmation: false);
        [$appointment] = AppointmentRecords::create($context, $job, $worker, $kind, Proposer::Tradesman, AppointmentState::AwaitingCustomer, $times, $deadline);

        return [$appointment, $times->ranges()];
    }

    /**
     * Existující termín zakázky pod zámkem; termín jiné zakázky je 404. Jestli čeká na zákazníka, rozhodne automat.
     *
     * @return array{Appointment, non-empty-list<TimeRange>}
     */
    private function offered(ActionContext $context, string $appointmentId): array
    {
        [$appointment] = AppointmentAccess::locked($context, $appointmentId, null);
        if (strcasecmp($appointment->job_id, $this->jobId) !== 0) {
            throw (new ModelNotFoundException)->setModel(Appointment::class, [$appointmentId]);
        }

        $parts = $appointment->parts();

        return [$appointment, $parts !== [] ? $parts : throw new LogicException("Termín {$appointmentId} nemá části.")];
    }
}
