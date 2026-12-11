<?php

namespace App\Domain\Assistant\Subjects;

use App\Domain\Company\Company;
use App\Support\Time\LocalDate;
use App\Support\Time\SpokenTime;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Dnešek a pásmo pro kontext tahu v pásmu firmy: rozhovor s řemeslníkem i místnost zákazníka (#444) ho
 * berou odsud, aby model „zítra“ nebo „příští středu“ přepočítal na data v obou stejně. Časy v kontextu
 * tahu (vstupy, historie místnosti, čekající otázky) mají posun tohoto pásma jako výsledky nástrojů
 * (#621, #663). Firmu čte z `CompanyContext` volajícího.
 */
final class TurnClock
{
    /** Na kolik dní dopředu (dnešek včetně) kontext tahu dává kalendář: dva týdny. */
    public const int CALENDAR_DAYS = 14;

    /** Označení týdne (od pondělí) podle odstupu od dnešního týdne v týdnech; 14 dní zasáhne nejvýš tři týdny (#221). */
    private const array WEEK_LABELS = [-1 => 'minulý týden', 0 => 'tento týden', 1 => 'příští týden', 2 => 'týden po příštím'];

    /** Teď v pásmu firmy. */
    public static function now(): CarbonImmutable
    {
        return CarbonImmutable::now(self::timezone()->name);
    }

    /** Pásmo firmy, ve kterém kontext tahu ukazuje modelu časy (#663). */
    public static function timezone(): Timezone
    {
        return Company::current()->timezone;
    }

    /**
     * Den okamžiku `$now` pro model: datum, den v týdnu česky a kalendář dnů dopředu.
     *
     * @return array{today: string, weekday: string, calendar: list<array{date: string, weekday: string, week: string}>}
     */
    public static function day(CarbonImmutable $now): array
    {
        return ['today' => $now->format('Y-m-d'), 'weekday' => self::weekday($now), 'calendar' => self::calendar($now)];
    }

    /**
     * Data a dny v týdnu na {@see CALENDAR_DAYS} dní od dneška včetně, v pásmu `$now`: model nepočítá
     * „příští středu“ z dne v týdnu, najde ji v seznamu (#221). `week` říká, jestli den leží v tomto, příštím
     * nebo přespříštím týdnu (týden začíná pondělím). Kód dává jen data, porozumění je na modelu.
     *
     * @return list<array{date: string, weekday: string, week: string}>
     */
    public static function calendar(CarbonImmutable $now): array
    {
        $days = [];
        for ($offset = 0; $offset < self::CALENDAR_DAYS; $offset++) {
            $day = $now->addDays($offset);
            $days[] = ['date' => $day->format('Y-m-d'), 'weekday' => self::weekday($day), 'week' => self::weekLabel($now, $day) ?? ''];
        }

        return $days;
    }

    /**
     * Označení týdne, do kterého leží `$day`, podle dnešního `$now` (týden začíná pondělím), nebo `null`,
     * když je den dál než týden po příštím nebo dřív než minulý týden: tam model uvidí jen datum.
     */
    public static function weekLabel(CarbonImmutable $now, CarbonImmutable $day): ?string
    {
        $mondays = fn (CarbonImmutable $at): int => LocalDate::fromString($at->startOfWeek(CarbonInterface::MONDAY)->format('Y-m-d'))->utcMidnight();

        return self::WEEK_LABELS[intdiv($mondays($day) - $mondays($now), 7 * 86400)] ?? null;
    }

    /** Den v týdnu česky (pro model, aby „zítra“ a „ve čtvrtek“ přepočítal na data). */
    public static function weekday(CarbonImmutable $at): string
    {
        return SpokenTime::weekday($at);
    }
}
