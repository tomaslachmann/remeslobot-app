<?php

namespace App\Domain\Appointments\Booking;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Appointments\Kinds\AppointmentKinds;
use App\Domain\Appointments\Offers\TimeOffers;
use App\Domain\Appointments\Parties\Party;
use App\Domain\Calendar\AppointmentKind;
use App\Domain\Company\Company;
use App\Support\Time\LocalTime;
use App\Support\Time\TimeRange;
use Carbon\CarbonImmutable;

/**
 * Nový čas termínu, jak ho aktér nabízí (podržení, návrh jiného času, přesun): části podle druhu,
 * lhůta na potvrzení a u aktéra, který vybírá z kalendáře, čas z kalendáře ({@see CalendarFit}).
 * Jediné místo té kontroly: akce termínů i nástroj podržení, který ji pustí dřív, než založí
 * poptávku (#345, G5), aby poptávka nevznikla k času, který podržet nejde.
 *
 * Čas, který Bára tomuhle zákazníkovi už doopravdy nabídla (#714, zakladatel 8. 11. 2026: „Dokud je
 * volný (Recommended)“), platí, dokud je v kalendáři volný a není v minulosti: lhůta z kalendáře je
 * ta z chvíle nabídky, ne od teď. Do kdy ho řemeslník potvrdí, je běžná lhůta, nejpozději ale
 * 18:00 den před termínem („Do večera před termínem (Recommended)“); když už je po ní, nejde ověřit.
 * Strop se týká jen času, který čeká na potvrzení: s povolenou oblastí je podržení rovnou domluvené.
 * Nabídka čas nezhoršuje: čas, který začíná až po běžné lhůtě od teď a šel by tedy podržet i bez
 * nabídky (zítřejší odpoledne ve čtvrtek v 19:00), se po večeru neodmítá a má běžnou lhůtu.
 */
final readonly class OfferedTimes
{
    private const string EVENING = '18:00';

    private const string OFFER_TAKEN = 'Ten nabídnutý čas už není volný.';

    private const string PAST = 'Ten nabídnutý čas už je pryč.';

    private const string TOO_LATE = 'Ten nabídnutý čas se už do večera před termínem nestihne ověřit.';

    public function __construct(
        private AppointmentKinds $kinds,
        private HoldDeadline $deadline,
        private CalendarFit $fit,
        private TimeOffers $offers,
    ) {}

    /**
     * @param  array<mixed>  $during  části termínu
     * @param  list<string>  $except  přesouvaný termín a jeho původní, jejichž čas přesun neblokuje
     * @param  string|null  $offeredTo  zákazník, kterému mohl být čas nabídnut; `null` = na nabídce nezáleží
     * @param  bool  $awaitsConfirmation  čeká termín na potvrzení ({@see self::awaitsConfirmation()})
     * @return array{AppointmentTimes, CarbonImmutable} části a lhůta na potvrzení
     *
     * @throws Rejection `invalid_times`, `calendar_not_configured`, `no_working_day` a odmítnutí {@see CalendarFit::check()}
     */
    public function check(Party $party, string $workerUserId, AppointmentKind $kind, array $during, array $except = [], ?string $offeredTo = null, bool $awaitsConfirmation = true): array
    {
        $rule = $this->kinds->of($kind);
        $times = AppointmentTimes::of($during, Company::current()->timezone);
        $rule->validate($times->ranges());
        $deadline = $this->deadline->after(CarbonImmutable::now());
        if (! $party->offersFromCalendar()) {
            return [$times, $deadline];
        }
        $offerDeadline = $offeredTo === null ? null : $this->offers->earliestReached($offeredTo, $workerUserId, $kind, $times);
        if ($offerDeadline === null) {
            $this->fit->check($workerUserId, $rule, $times, $deadline, $except);

            return [$times, $deadline];
        }
        $confirmBy = $this->confirmBy($times, $deadline, $awaitsConfirmation);
        try {
            $this->fit->check($workerUserId, $rule, $times, $offerDeadline, $except);
        } catch (Rejection $rejection) {
            throw $rejection->reasonCode === 'time_not_free' ? new Rejection('time_not_free', self::OFFER_TAKEN) : $rejection;
        }

        return [$times, $confirmBy];
    }

    /**
     * Čeká nové podržení aktéra na potvrzení? Ne, když aktér potvrzuje za stranu, na kterou by čekalo
     * (parťák s povolením oblasti, zakladatel 3. 11. 2026: „Rovnou domluvený“).
     */
    public function awaitsConfirmation(Party $party, Actor $actor): bool
    {
        $side = $party->side($actor);

        return $side === null || $side->awaiting() !== $party->proposer()?->side()->other()->awaiting();
    }

    /**
     * Do kdy se nabídnutý čas potvrdí. Po večeru před termínem se neodmítá a má běžnou lhůtu čas, který
     * nečeká na potvrzení, a čas, který běžná lhůta stihne i bez nabídky.
     *
     * @throws Rejection `before_hold_deadline`
     */
    private function confirmBy(AppointmentTimes $times, CarbonImmutable $deadline, bool $awaitsConfirmation): CarbonImmutable
    {
        $now = CarbonImmutable::now();
        if ($times->ranges()[0]->start <= $now) {
            throw new Rejection('before_hold_deadline', self::PAST);
        }
        $capped = min($deadline, $this->eveningBefore($times));
        if ($capped > $now) {
            return $capped;
        }
        if ($awaitsConfirmation && ! $this->startsAfter($times, $deadline)) {
            throw new Rejection('before_hold_deadline', self::TOO_LATE, ['hold_expires_at' => $capped->toIso8601String()]);
        }

        return $deadline;
    }

    /** Začíná každá část až po lhůtě? Stejná mez jako u času bez nabídky ({@see CalendarFit::check()}). */
    private function startsAfter(AppointmentTimes $times, CarbonImmutable $deadline): bool
    {
        return array_all($times->ranges(), fn (TimeRange $range): bool => $range->start >= $deadline);
    }

    /** 18:00 v pásmu firmy den před první částí termínu. */
    private function eveningBefore(AppointmentTimes $times): CarbonImmutable
    {
        return Company::current()->timezone->day($times->days[0][1]->previous())->occurrences(LocalTime::fromString(self::EVENING))[0];
    }
}
