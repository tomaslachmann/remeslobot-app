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
use App\Domain\Appointments\Booking\CollisionGuard;
use App\Domain\Appointments\Booking\OfferedTimes;
use App\Domain\Appointments\Booking\OpenJob;
use App\Domain\Appointments\Consumers\CustomerConfirmations;
use App\Domain\Appointments\Internal\AppointmentRecords;
use App\Domain\Appointments\Internal\AppointmentStates;
use App\Domain\Appointments\Lifecycle\Command;
use App\Domain\Appointments\Lifecycle\Lifecycle;
use App\Domain\Appointments\Parties\Parties;
use App\Domain\Appointments\Proposer;
use App\Domain\Calendar\AppointmentKind;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobCustomer;
use App\Support\Time\TimeRange;

/**
 * Zapíše termín, který řemeslník domluvil se zákazníkem mimo aplikaci (po telefonu, osobně), rovnou jako domluvený
 * (#1598; zakladatel 25. 11. 2026: „Sama na výslovný pokyn (Doporučeno)“, zapíše hned a v deníku zůstane krok, který
 * jde vrátit). Zákazník nic nedostane: událost nese `agreed_outside_app` ({@see CustomerConfirmations}).
 *
 * Jen strana řemeslníka: řemeslník sám, nebo Bára na jeho výslovný pokyn ({@see Actor::assistantFor()}), takže
 * volná za uživatele ({@see FreeForUser}). Zákazník ani Bára v jeho rozhovoru tudy nejdou, ani s povolením oblasti
 * (`CustomerNever` u brány a {@see self::TRADESMAN_ONLY} tady pro aktéra bez brány). Termín patří členovi, který
 * mluví (řemeslník, za kterého jedná i Bára); čas určuje on a z kalendáře se nemezí. Termín vznikne jako nabídka řemeslníka ({@see AppointmentRecords::create()}) a v téže transakci ho
 * domluví řádek automatu `record_agreed`. Čas domluveného termínu odmítne databáze (`time_taken`), čas jiného čekajícího
 * termínu {@see CollisionGuard::refuse()} (`collides_with_hold`): srážku tenhle zápis nerozhoduje.
 */
final readonly class RecordAgreedAppointment implements Action, ConcernsCustomer, ConcernsJob, CustomerNever, FreeForUser
{
    public const string TRADESMAN_ONLY = 'tradesman_side_only';

    /**
     * @param  list<TimeRange>  $during  části termínu, u zaměření jedna
     */
    public function __construct(
        public string $jobId,
        public AppointmentKind $kind,
        public array $during,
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
     * @throws Rejection `tradesman_side_only`, `job_closed`, `invalid_times`, `collides_with_hold`, `time_taken`
     */
    public function handle(ActionContext $context): array
    {
        $worker = $context->actor->id;
        if (! $context->actor->actsForUser() || $worker === null) {
            throw new Rejection(self::TRADESMAN_ONLY, 'Termín domluvený mimo aplikaci zapisuje jen řemeslník, nebo Bára na jeho pokyn.');
        }
        $party = app(Parties::class)->of($context->actor);
        $job = AggregateLookup::find(Job::class, $this->jobId);
        $party->authorize($context->actor, $job);
        app(OpenJob::class)->require($job);
        [$times, $deadline] = app(OfferedTimes::class)->check($party, $worker, $this->kind, $this->during, awaitsConfirmation: false);

        [$appointment] = AppointmentRecords::create($context, $job, $worker, $this->kind, Proposer::Tradesman, AppointmentState::AwaitingCustomer, $times, $deadline);
        // Pod zámkem pracovníka po zápisu částí, stejně jako u podržení: souběžný termín téhož času uvidí.
        app(CollisionGuard::class)->refuse($appointment);
        $result = AppointmentStates::apply($context, $appointment, Lifecycle::transition(Command::RecordAgreed, $appointment->state, $party->side($context->actor)));
        $span = $times->span();

        // Čas pro krok v deníku (`AgreedAppointmentStep`), který vidí jen výsledek příkazu.
        return [...$result, 'starts_unix' => $span->start->getTimestamp(), 'ends_unix' => $span->end->getTimestamp()];
    }
}
