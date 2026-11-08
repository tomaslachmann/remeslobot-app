<?php

namespace App\Domain\Appointments\Booking;

use App\Domain\Actions\Rejection;
use App\Domain\Appointments\Kinds\AppointmentKinds;
use App\Domain\Appointments\Parties\Party;
use App\Domain\Calendar\AppointmentKind;
use App\Domain\Company\Company;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Support\Time\LocalTime;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

/**
 * Nový čas termínu, jak ho aktér nabízí (podržení, návrh jiného času, přesun): části podle druhu,
 * lhůta na potvrzení a u aktéra, který vybírá z kalendáře, čas z kalendáře ({@see CalendarFit}).
 * Jediné místo té kontroly: akce termínů i nástroj podržení, který ji pustí dřív, než založí
 * poptávku (#345, G5), aby poptávka nevznikla k času, který podržet nejde.
 *
 * Čas, který Bára tomuhle zákazníkovi už doopravdy nabídla (#714, zakladatel 8. 11. 2026: „Dokud je
 * volný (Recommended)“), platí, dokud je v kalendáři volný a není v minulosti: lhůta z kalendáře se
 * počítá od chvíle nabídky, ne od teď. Do kdy ho řemeslník potvrdí, je běžná lhůta, nejpozději ale
 * 18:00 den před termínem („Do večera před termínem (Recommended)“); když už je po ní, nejde ověřit.
 */
final readonly class OfferedTimes
{
    private const string EVENING = '18:00';

    private const string OFFER_TAKEN = 'Ten nabídnutý čas už mezitím někdo obsadil, takže už není.';

    private const string TOO_LATE = 'Ten nabídnutý čas se už do večera před termínem nestihne ověřit.';

    public function __construct(
        private AppointmentKinds $kinds,
        private HoldDeadline $deadline,
        private CalendarFit $fit,
    ) {}

    /**
     * @param  array<mixed>  $during  části termínu
     * @param  list<string>  $except  přesouvaný termín a jeho původní, jejichž čas přesun neblokuje
     * @param  string|null  $offeredTo  zákazník, kterému mohl být čas nabídnut; `null` = na nabídce nezáleží
     * @return array{AppointmentTimes, CarbonImmutable} části a lhůta na potvrzení
     *
     * @throws Rejection `invalid_times`, `calendar_not_configured`, `no_working_day` a odmítnutí {@see CalendarFit::check()}
     */
    public function check(Party $party, string $workerUserId, AppointmentKind $kind, array $during, array $except = [], ?string $offeredTo = null): array
    {
        $rule = $this->kinds->of($kind);
        $times = AppointmentTimes::of($during, Company::current()->timezone);
        $rule->validate($times->ranges());
        $deadline = $this->deadline->after(CarbonImmutable::now());
        if (! $party->offersFromCalendar()) {
            return [$times, $deadline];
        }
        $offeredAt = $offeredTo === null ? null : $this->offeredAt($offeredTo, $workerUserId, $kind, $times);
        if ($offeredAt === null) {
            $this->fit->check($workerUserId, $rule, $times, $deadline, $except);

            return [$times, $deadline];
        }
        $confirmBy = min($deadline, $this->eveningBefore($times));
        if ($confirmBy <= CarbonImmutable::now()) {
            throw new Rejection('before_hold_deadline', self::TOO_LATE, ['hold_expires_at' => $confirmBy->toIso8601String()]);
        }
        try {
            $this->fit->check($workerUserId, $rule, $times, $this->deadline->after($offeredAt), $except);
        } catch (Rejection $rejection) {
            throw $rejection->reasonCode === 'time_not_free' ? new Rejection('time_not_free', self::OFFER_TAKEN) : $rejection;
        }

        return [$times, $confirmBy];
    }

    /**
     * Kdy Bára zákazníkovi čas nabídla: nejdřívější nabídka každé části, ta poslední z nich. `null` =
     * některou část nikdy nedostal ve zprávě, která doopravdy odešla. Čte ve firmě z kontextu volajícího.
     */
    private function offeredAt(string $personId, string $workerUserId, AppointmentKind $kind, AppointmentTimes $times): ?CarbonImmutable
    {
        $latest = null;
        foreach ($times->ranges() as $range) {
            $at = DB::table('time_offers as offer')
                ->join('room_messages as message', fn (JoinClause $join) => $join->on('message.company_id', 'offer.company_id')->on('message.id', 'offer.message_id'))
                ->where(['offer.person_id' => $personId, 'offer.worker_user_id' => $workerUserId, 'offer.kind' => $kind->value])
                ->where('offer.starts_at', '<=', $range->start->toIso8601String())
                ->where('offer.ends_at', '>=', $range->end->toIso8601String())
                ->whereIn('message.status', array_column(OutboundStatus::reached(), 'value'))
                ->min('offer.offered_at');
            if (! is_string($at)) {
                return null;
            }
            $offered = CarbonImmutable::parse($at);
            $latest = $latest === null ? $offered : max($latest, $offered);
        }

        return $latest;
    }

    /** 18:00 v pásmu firmy den před první částí termínu. */
    private function eveningBefore(AppointmentTimes $times): CarbonImmutable
    {
        return Company::current()->timezone->day($times->days[0][1]->previous())->occurrences(LocalTime::fromString(self::EVENING))[0];
    }
}
