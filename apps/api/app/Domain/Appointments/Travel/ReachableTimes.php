<?php

namespace App\Domain\Appointments\Travel;

use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Booking\AlternativeSlots;
use App\Domain\Calendar\AppointmentKind;
use App\Domain\Calendar\AppointmentState;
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
 * vybral ({@see self::fits()}), a okno, které už nabídla ({@see self::stillReachable()}). Cestu počítá jen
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
    ) {}

    /**
     * První volné časy člena, které stihne i s cestou k `$placeId`, nejvýš jeden za den, na dva týdny dopředu
     * ({@see AlternativeSlots::upcoming()}). Dny se počítají po `$count`, dokud časů není dost, aby se kvůli dvěma
     * časům nehledala místa všech termínů dvou týdnů.
     *
     * @param  string|null  $placeId  ověřené místo, kam se jede; `null` = časy jsou jen podle kalendáře
     * @param  positive-int  $count
     * @param  int|null  $fallbackMinutes  délka času, když ji neurčuje druh (práce); bez ní práce žádný čas nemá
     * @return list<TimeRange>
     */
    public function first(string $companyId, string $workerUserId, AppointmentKind $kind, ?string $placeId, CarbonImmutable $now, ?int $fallbackMinutes = null, int $count = 2): array
    {
        $read = CompanyContext::run($companyId, function () use ($workerUserId, $kind, $now): ?array {
            $free = $this->slots->upcoming($workerUserId, $kind, $now);
            $timezone = Company::current()->timezone;

            return $free === null ? null : [$free->minutes, $this->neighbours->of($workerUserId, $free->windows, $timezone, []), self::homeOf($workerUserId), $timezone];
        });
        $minutes = $read[0] ?? $fallbackMinutes;
        if ($read === null || $minutes === null) {
            return [];
        }
        [, $legs, $home, $timezone] = $read;
        $found = [];
        foreach (array_chunk(self::byDay($legs, $timezone), $count) as $days) {
            $travelled = $this->travel->shorten($companyId, array_merge(...$days), $minutes, $placeId, $home);
            $windows = $placeId === null
                ? array_map(fn (TravelledWindow $window) => $window->during, $travelled->windows)
                : array_values(array_filter(array_map(fn (TravelledWindow $window) => self::rounded($window->during), $travelled->windows)));
            $found = [...$found, ...AlternativeSlots::firstPerDay($timezone, $windows, $minutes, $count - count($found))];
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
     * @return list<TimeRange>
     */
    public function insteadOf(string $companyId, string $workerUserId, AppointmentKind $kind, TimeRange $wanted, ?string $jobId): array
    {
        $placeId = $jobId === null ? null : CompanyContext::run($companyId, fn (): ?string => self::placeOf($jobId));

        return $this->first($companyId, $workerUserId, $kind, $placeId, CarbonImmutable::now(), (int) $wanted->start->diffInMinutes($wanted->end));
    }

    /**
     * Stihne člen termín v čase `$parts` i s cestou k místu realizace zakázky `$jobId`? Každá část se posuzuje jako okno
     * bez vůle: cesta z ní nesmí nic ubrat. Jiný termín, který se s částí kryje, sousedem není; o srážce ani o tom, jestli
     * je volno, se tu nerozhoduje. Zakázka bez ověřeného místa a firma bez kalendáře projdou.
     *
     * @param  non-empty-list<TimeRange>  $parts
     */
    public function fits(string $companyId, string $workerUserId, AppointmentKind $kind, array $parts, string $jobId): bool
    {
        [$placeId, $home, $legs] = CompanyContext::run($companyId, function () use ($workerUserId, $kind, $parts, $jobId): array {
            $placeId = self::placeOf($jobId);
            $timezone = Company::current()->timezone;
            $legs = [];
            foreach ($placeId === null ? [] : $parts as $part) {
                $free = $this->slots->windows($workerUserId, $kind, self::dayOf($part, $timezone), CarbonImmutable::now());
                // Volná okna dne říkají, odkdy dokdy člen ten den jezdí; sousedy má jen část sama.
                $legs = $free === null ? $legs : [...$legs, $this->neighbours->of($workerUserId, [$part, ...$free->windows], $timezone, [])[0]];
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
     * Platí cesta, se kterou okno kolem `$during` vzniklo? Porovná jen otisk ({@see WindowLegs::basis()}) s dneškem, trasy
     * se neptá. Kam se jelo, okno neříká, proto stačí shoda pro některé z míst `$placeIds`. V tahu po potvrzení jiného času
     * se okna hledají, jako by termín čekající na zákazníka neblokoval, proto platí i otisk bez něj.
     *
     * @param  string|null  $basis  otisk z okna; `null` = okno vzniklo jen podle kalendáře
     * @param  list<string|null>  $placeIds  kam se k zákazníkovi může jet
     */
    public function stillReachable(string $workerUserId, AppointmentKind $kind, TimeRange $during, ?string $basis, array $placeIds, ?string $personId, CarbonImmutable $now): bool
    {
        if ($basis === null) {
            return in_array(null, $placeIds, true);
        }
        $timezone = Company::current()->timezone;
        $home = self::homeOf($workerUserId);
        $offered = $personId === null ? [] : self::awaitingCustomer($personId);
        foreach ($offered === [] ? [[]] : [[], $offered] as $except) {
            $windows = $this->slots->windows($workerUserId, $kind, self::dayOf($during, $timezone), $now, $except)->windows ?? [];
            $leg = WindowLegs::around($this->neighbours->of($workerUserId, $windows, $timezone, $except), $during);
            if ($leg !== null && array_any($placeIds, fn (?string $placeId): bool => $leg->basis($placeId, $home) === $basis)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> termíny člověka, které čekají na jeho odpověď */
    private static function awaitingCustomer(string $personId): array
    {
        /** @var list<string> */
        return Appointment::query()->where('state', AppointmentState::AwaitingCustomer->value)
            ->whereIn('job_id', Job::query()->where('customer_person_id', $personId)->select('id'))->pluck('id')->all();
    }

    private static function placeOf(string $jobId): ?string
    {
        return Job::query()->find($jobId)?->site()?->placeId;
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

    /** Okno od nejbližší celé čtvrthodiny; `null`, když v něm žádná není. */
    private static function rounded(TimeRange $window): ?TimeRange
    {
        $step = self::ROUND_MINUTES * 60;
        $start = CarbonImmutable::createFromTimestampUTC((int) ceil($window->start->getTimestamp() / $step) * $step);

        return $start < $window->end ? new TimeRange($start, $window->end) : null;
    }
}
