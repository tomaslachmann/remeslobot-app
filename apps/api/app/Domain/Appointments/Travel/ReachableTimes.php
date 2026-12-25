<?php

namespace App\Domain\Appointments\Travel;

use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\AppointmentDay;
use App\Domain\Appointments\Booking\AlternativeSlots;
use App\Domain\Appointments\Calendar\StoredAppointments;
use App\Domain\Calendar\AppointmentKind;
use App\Domain\Company\Company;
use App\Domain\Company\HomeBase\HomeBase;
use App\Domain\Company\Membership;
use App\Domain\Jobs\Job;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\TimeRange;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;

/**
 * Konkrétní časy s cestou řemeslníka (#143): volné časy, které Bára nabídne ({@see self::first()}), čas, který si zákazník
 * vybral ({@see self::fits()}), a okno nebo čas, které už nabídla ({@see self::stillReachable()}). Cestu počítá jen
 * {@see WindowTravel}, stejně jako u volných oken; tady se jen vybírá, čeho se zeptat. Pracovní doba je včetně cesty
 * (zakladatel 22. 12. 2026: „Ano, pracovní doba včetně cesty (Doporučeno)“). Neznámá cesta čas nevyřadí, rozhoduje pak
 * jen kalendář.
 *
 * `first()` a `fits()` čtou kalendář ve vlastní transakci firmy a síť volají až po ní, proto se volají mimo transakci.
 * `stillReachable()` síť nevolá a čte ve firmě z `CompanyContext::run()` volajícího.
 */
final readonly class ReachableTimes
{
    /** Na kolik minut se zaokrouhlí nahoru začátek, který vybírá kód; 8:21 zákazníkovi nikdo neřekne. */
    private const int ROUND_MINUTES = 15;

    public function __construct(
        private AlternativeSlots $slots,
        private DayNeighbours $neighbours,
        private WindowTravel $travel,
        private StoredAppointments $appointments,
    ) {}

    /**
     * První volné časy člena, které stihne i s cestou k `$placeId`, nejvýš jeden za den, na dva týdny dopředu
     * ({@see AlternativeSlots::upcoming()}). Dny se počítají po `$count`, dokud časů není dost, aby se kvůli dvěma
     * časům nehledala místa všech termínů dvou týdnů. Když mezitím vyprší čas na cesty, další dny jsou jen podle kalendáře:
     * na trasy se kvůli nim už nečeká, jen první dotaz má vlastní limit služby. Otisk cesty nese i takový čas: neznámá cesta
     * ho nevyřadí, ale změna místa nebo sousedů ano.
     *
     * @param  string|null  $placeId  ověřené místo, kam se jede; `null` = časy jsou jen podle kalendáře
     * @param  positive-int  $count
     * @param  int|null  $fallbackMinutes  délka času, když ji neurčuje druh (práce); bez ní práce žádný čas nemá
     * @param  list<string>  $except  termíny zákazníka, které svůj čas ještě drží, ale nejsou sousedé: místo nich se čas hledá
     * @param  CarbonImmutable|null  $notBefore  čas začne nejdřív tady, i uprostřed dne (konec zapsaného obsazeného času, #1611)
     * @return list<ReachableTime>
     */
    public function first(string $companyId, string $workerUserId, AppointmentKind $kind, ?string $placeId, CarbonImmutable $now, ?int $fallbackMinutes = null, int $count = 2, array $except = [], ?CarbonImmutable $notBefore = null): array
    {
        $read = CompanyContext::run($companyId, function () use ($workerUserId, $kind, $now, $except): ?array {
            $free = $this->slots->upcoming($workerUserId, $kind, $now);
            $timezone = Company::current()->timezone;

            return $free === null ? null : [$free->minutes, $this->neighbours->of($workerUserId, $free->windows, $timezone, $except), self::homeOf($workerUserId), $timezone];
        });
        $minutes = $read[0] ?? $fallbackMinutes;
        if ($read === null || $minutes === null) {
            return [];
        }
        [, $legs, $home, $timezone] = $read;
        $found = [];
        $routedPlaceId = $placeId;
        // Jeden rozpočet na celý dotaz, ne na každou část dnů; platí pro polohy i pro další dotaz na trasy.
        $lookupUntil = WindowTravel::lookupUntil();
        foreach (array_chunk(self::byDay($legs, $timezone), $count) as $part => $days) {
            if ($part > 0 && microtime(true) >= $lookupUntil) {
                $routedPlaceId = null;
            }
            $travelled = $this->travel->shorten($companyId, array_merge(...$days), $minutes, $routedPlaceId, $home, $lookupUntil);
            $windows = $routedPlaceId === null
                ? array_map(fn (TravelledWindow $window) => $window->during, $travelled->windows)
                : array_values(array_filter(array_map(fn (TravelledWindow $window) => self::rounded($window->during), $travelled->windows)));
            foreach (AlternativeSlots::firstPerDay($timezone, self::notBefore($windows, $notBefore), $minutes, $count - count($found)) as $during) {
                $found[] = new ReachableTime($during, WindowLegs::around($legs, $during)?->basis($placeId, $home));
            }
            if (count($found) >= $count) {
                break;
            }
        }

        return $found;
    }

    /**
     * Jiné volné časy místo `$wanted`, který zákazník nedostal, i s cestou k místu realizace zakázky `$jobId`; bez zakázky
     * (poptávka nevznikla) jen podle kalendáře.
     *
     * @param  string|null  $heldId  podržení, které se právě srazilo nebo přesouvá a místo kterého se čas hledá
     * @return list<TimeRange>
     */
    public function insteadOf(string $companyId, string $workerUserId, AppointmentKind $kind, TimeRange $wanted, ?string $jobId, ?string $heldId = null): array
    {
        [$placeId, $own] = CompanyContext::run($companyId, function () use ($jobId, $heldId): array {
            $job = $jobId === null ? null : Job::query()->find($jobId);

            $held = $heldId === null ? null : Appointment::query()->find($heldId);

            return [$job?->site()?->placeId, [...DayNeighbours::ownOffers($job?->customer_person_id), ...($held?->ownTimeIds() ?? [])]];
        });

        $times = $this->first($companyId, $workerUserId, $kind, $placeId, CarbonImmutable::now(), (int) $wanted->start->diffInMinutes($wanted->end), except: $own);

        return array_map(fn (ReachableTime $time): TimeRange => $time->during, $times);
    }

    /**
     * Stihne člen termín v čase `$parts` i s cestou k místu realizace zakázky `$jobId`? Každá část se posuzuje jako okno
     * bez vůle: cesta z ní nesmí nic ubrat. Jiný termín, který se s částí kryje, sousedem není; o srážce ani o tom, jestli
     * je volno, se tu nerozhoduje. Zakázka bez ověřeného místa a firma bez kalendáře projdou.
     *
     * @param  non-empty-list<TimeRange>  $parts
     * @param  list<string>  $except  přesouvaný termín a jeho původní: ze svého dosavadního času se už nepojede
     */
    public function fits(string $companyId, string $workerUserId, array $parts, string $jobId, array $except = []): bool
    {
        [$placeId, $home, $legs] = CompanyContext::run($companyId, function () use ($workerUserId, $parts, $jobId, $except): array {
            $job = Job::query()->find($jobId);
            $placeId = $job?->site()?->placeId;
            $own = [...DayNeighbours::ownOffers($job?->customer_person_id), ...$except];
            $timezone = Company::current()->timezone;
            $legs = [];
            foreach ($placeId === null ? [] : $parts as $part) {
                $day = self::dayOf($part, $timezone);
                // Odkdy dokdy člen ten den jezdí, říká volno bez termínů, i krátké (práce nemá nejkratší délku): termín
                // na kraji dne, se kterým se část kryje, by jinak posunul i odjezd z výchozího místa. Sousedy má jen část sama.
                $booked = array_map(fn (AppointmentDay $other): string => $other->appointment_id, $this->appointments->occupying($workerUserId, $day));
                $free = $this->slots->windows($workerUserId, AppointmentKind::Work, $day, CarbonImmutable::now(), $booked);
                $legs = $free === null ? $legs : [...$legs, $this->neighbours->of($workerUserId, [$part, ...$free->windows], $timezone, $own)[0]];
            }

            return [$placeId, self::homeOf($workerUserId), $legs];
        });
        if ($legs === []) {
            return true;
        }
        $kept = $this->travel->shorten($companyId, $legs, null, $placeId, $home)->windows;

        return count($kept) === count($legs)
            && array_all($kept, fn (TravelledWindow $window, int $index): bool => $window->during->contains($legs[$index]->window));
    }

    /**
     * Platí cesta, se kterou vzniklo okno kolem `$during` nebo čas `$during` sám? Porovná jen otisk ({@see WindowLegs::basis()})
     * s dneškem, trasy se neptá. Kam se jelo, otisk neříká, proto stačí shoda pro některé z míst `$placeIds`. V tahu po
     * potvrzení jiného času se okna hledají, jako by nabídka čekající na zákazníka neblokovala, proto platí i otisk s takovými okny.
     * V tahu, který přesouvá podržení zákazníka, zase to podržení není soused, proto platí i otisk bez něj.
     *
     * @param  string|null  $basis  otisk z okna nebo času; `null` = vznikly jen podle kalendáře
     * @param  list<string|null>  $placeIds  kam se k zákazníkovi může jet
     */
    public function stillReachable(string $workerUserId, AppointmentKind $kind, TimeRange $during, ?string $basis, array $placeIds, ?string $personId, CarbonImmutable $now): bool
    {
        if ($basis === null) {
            return in_array(null, $placeIds, true);
        }
        $timezone = Company::current()->timezone;
        $home = self::homeOf($workerUserId);
        $offered = DayNeighbours::ownOffers($personId);
        foreach ($offered === [] ? [[]] : [[], $offered] as $except) {
            $windows = $this->slots->windows($workerUserId, $kind, self::dayOf($during, $timezone), $now, $except)->windows ?? [];
            foreach ([[], ...DayNeighbours::ownHolds($personId)] as $moved) {
                $leg = WindowLegs::around($this->neighbours->of($workerUserId, $windows, $timezone, [...$offered, ...$moved]), $during);
                if ($leg !== null && array_any($placeIds, fn (?string $placeId): bool => $leg->basis($placeId, $home) === $basis)) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function homeOf(string $workerUserId): ?HomeBase
    {
        return Membership::activeFor($workerUserId)?->homeBase();
    }

    private static function dayOf(TimeRange $during, Timezone $timezone): TimeRange
    {
        $day = $timezone->localDate($during->start);

        return $timezone->days($day, $day);
    }

    /**
     * @param  list<WindowLegs>  $legs  v pořadí začátku
     * @return list<non-empty-list<WindowLegs>> okna po místních dnech
     */
    private static function byDay(array $legs, Timezone $timezone): array
    {
        $days = [];
        foreach ($legs as $leg) {
            $days[(string) $timezone->localDate($leg->window->start)][] = $leg;
        }

        return array_values($days);
    }

    /**
     * Okna bez části před `$notBefore`; zkrácené začíná celou čtvrthodinou.
     *
     * @param  list<TimeRange>  $windows
     * @return list<TimeRange>
     */
    private static function notBefore(array $windows, ?CarbonImmutable $notBefore): array
    {
        if ($notBefore === null) {
            return $windows;
        }
        $left = array_filter($windows, fn (TimeRange $window): bool => $window->end > $notBefore);

        return array_values(array_filter(array_map(
            fn (TimeRange $window): ?TimeRange => $window->start >= $notBefore ? $window : self::rounded(new TimeRange($notBefore, $window->end)),
            $left,
        )));
    }

    /** Okno od nejbližší celé čtvrthodiny; `null`, když v něm žádná není. */
    private static function rounded(TimeRange $window): ?TimeRange
    {
        $step = self::ROUND_MINUTES * 60;
        $start = CarbonImmutable::createFromTimestampUTC((int) ceil($window->start->getTimestamp() / $step) * $step);

        return $start < $window->end ? new TimeRange($start, $window->end) : null;
    }
}
