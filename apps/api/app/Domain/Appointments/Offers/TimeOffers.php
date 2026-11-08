<?php

namespace App\Domain\Appointments\Offers;

use App\Domain\Appointments\Booking\AppointmentTimes;
use App\Domain\Calendar\AppointmentKind;
use App\Domain\Rooms\Outbound\OutboundStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

/**
 * Co už Bára zákazníkovi doopravdy nabídla (#714): čtení nabídek, které zapsala {@see RecordTimeOffers}.
 * Platí jen nabídka ve zprávě, která zákazníkovi odešla. Čte ve firmě z kontextu volajícího.
 */
final readonly class TimeOffers
{
    /**
     * Lhůta, kterou čas prošel, když ho Bára nabízela: nejdřívější lhůta každé části, z nich ta
     * nejpozdější. `null` = některou část člověk nedostal ve zprávě, která odešla.
     */
    public function earliestReached(string $personId, string $workerUserId, AppointmentKind $kind, AppointmentTimes $times): ?CarbonImmutable
    {
        $latest = null;
        foreach ($times->ranges() as $range) {
            $deadline = DB::table('time_offers as offer')
                ->join('room_messages as message', fn (JoinClause $join) => $join->on('message.company_id', 'offer.company_id')->on('message.id', 'offer.message_id'))
                ->where(['offer.person_id' => $personId, 'offer.worker_user_id' => $workerUserId, 'offer.kind' => $kind->value])
                ->where('offer.starts_at', '<=', $range->start->toIso8601String())
                ->where('offer.ends_at', '>=', $range->end->toIso8601String())
                ->whereIn('message.status', array_column(OutboundStatus::reached(), 'value'))
                ->min('offer.hold_deadline');
            if (! is_string($deadline)) {
                return null;
            }
            $found = CarbonImmutable::parse($deadline);
            $latest = $latest === null ? $found : max($latest, $found);
        }

        return $latest;
    }
}
