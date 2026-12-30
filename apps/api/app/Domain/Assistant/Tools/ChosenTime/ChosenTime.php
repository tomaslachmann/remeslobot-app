<?php

namespace App\Domain\Assistant\Tools\ChosenTime;

use App\Domain\Actions\Rejection;
use App\Domain\Appointments\Booking\OfferedTimes;
use App\Domain\Appointments\Parties\Parties;
use App\Domain\Appointments\Travel\ReachableTimes;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Calendar\AppointmentKind;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\TimeRange;

/**
 * Čas, který si zákazník v rozhovoru vybral, před zápisem: jde ho nabídnout podle kalendáře a stihne ho řemeslník i s cestou
 * (#143)? Když ne, které časy nabídnout místo něj. Sdílí ho nová návštěva i změna času té, kterou už zákazník má (#137).
 */
final readonly class ChosenTime
{
    /** Proč volný čas nejde, když se do něj nevejde cesta; odkud řemeslník jede, zákazník neví. */
    public const string NO_TRAVEL = 'V kalendáři je volno, ale řemeslník by v ten čas nestihl cestu k zákazníkovi nebo od něj. Zákazníkovi řekni jen, že ten čas nevychází.';

    /** Kód odmítnutí {@see self::NO_TRAVEL}: pro zákazníka totéž jako obsazený čas. */
    public const string NO_TRAVEL_CODE = 'time_not_free';

    /** Odmítnutí času, ke kterým model dostane volné časy, které nabídnout jde. */
    private const array REFUSALS = ['before_hold_deadline', self::NO_TRAVEL_CODE, 'time_taken', 'invalid_length', 'invalid_times', 'collides_with_hold'];

    public function __construct(private OfferedTimes $offered, private Parties $parties, private ReachableTimes $reachable) {}

    /**
     * Proč akce čas odmítne (kalendář, lhůta), nebo `null`.
     *
     * @param  non-empty-list<TimeRange>  $parts
     * @param  list<string>  $except  měněný termín a jeho původní, jejichž čas nový neblokuje
     */
    public function refusal(ToolRun $run, string $workerUserId, AppointmentKind $kind, array $parts, array $except = []): ?Rejection
    {
        try {
            CompanyContext::run($run->turn->companyId, fn () => $this->offered->check($this->parties->of($run->actor()), $workerUserId, $kind, $parts, $except));

            return null;
        } catch (Rejection $rejection) {
            return $rejection;
        }
    }

    /**
     * Je volno, ale řemeslník by nestihl cestu? Obsazený čas odmítne a vysvětlí akce, na cestu se kvůli němu nikdo neptá.
     *
     * @param  non-empty-list<TimeRange>  $parts
     * @param  list<string>  $except  jako u {@see self::refusal()}
     */
    public function missesTravel(ToolRun $run, string $workerUserId, AppointmentKind $kind, array $parts, string $jobId, array $except = []): bool
    {
        return $this->refusal($run, $workerUserId, $kind, $parts, $except) === null
            && ! $this->reachable->fits($run->turn->companyId, $workerUserId, $parts, $jobId, $except);
    }

    /** Týká se odmítnutí `$code` času, takže pomůže jiný? */
    public static function refusesTime(string $code): bool
    {
        return in_array($code, self::REFUSALS, true);
    }

    /**
     * Volné časy místo `$wanted`, který kvůli `$code` nejde; u odmítnutí, které se času netýká, žádné.
     *
     * @return list<TimeRange>
     */
    public function instead(ToolRun $run, string $code, string $workerUserId, AppointmentKind $kind, TimeRange $wanted, ?string $jobId, ?string $changedId = null): array
    {
        return self::refusesTime($code) ? $this->reachable->insteadOf($run->turn->companyId, $workerUserId, $kind, $wanted, $jobId, $changedId) : [];
    }
}
