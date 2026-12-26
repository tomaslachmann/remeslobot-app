<?php

namespace App\Domain\Rooms\Outbound;

use App\Domain\Actions\Rejection;
use App\Domain\Company\Company;
use App\Domain\Rooms\Outbound\Actions\ClaimMessage;
use App\Domain\Rooms\Outbound\Settings\InitiationWindow;
use App\Domain\Rooms\Outbound\Windows\MessageWindow;
use App\Support\Time\HolidayCalendar;
use App\Support\Time\NoHolidays;
use App\Support\Time\WorkingHours;
use Carbon\CarbonImmutable;

/**
 * Tiché hodiny zahajovaných zpráv (CONTEXT: Tiché hodiny): zpráva, kterou parťák zahajuje,
 * smí odejít jen v okně podle obsahu ({@see MessageWindow}, výchozí okno firmy
 * {@see InitiationWindow}: Po–Pá 8–18 bez svátků) a nikdy
 * v pevné zdi 22:00–06:00 času firmy, kterou žádné nastavení nepřebije (rozhodnutí zakladatele
 * 3. 11. 2026, bod 8). Kontroluje se při zařazení i znovu těsně před odesláním.
 */
final readonly class QuietHours
{
    /** Od kdy pevná zeď v čase firmy platí: po této hodině parťák zákazníkovi sám nezačne. */
    public const string WALL_FROM = '22:00';

    /** Do kdy pevná zeď v čase firmy platí. */
    public const string WALL_UNTIL = '06:00';

    /** Bezpečnostní mez hledání průniku okna a zdi; skutečná okna se protnou za pár kroků. */
    private const int MAX_STEPS = 32;

    /** Kolik dní nazpět hledá {@see self::lastOpeningBefore()}; okno firmy se opakuje po týdnu. */
    private const int LOOKBACK_DAYS = 14;

    public function __construct(private HolidayCalendar $holidays) {}

    /**
     * Nejbližší okamžik od `$now` (včetně), kdy smí zahajovaná zpráva odejít: `$now`, když
     * tiché hodiny nejsou; `null`, když okno do roka nezačne (řemeslník zahajování vypnul).
     * Firma je z aktivního kontextu, `$window` je okno zprávy ({@see MessageWindow::of()}).
     */
    public function opensAt(Company $company, CarbonImmutable $now, WorkingHours $window): ?CarbonImmutable
    {
        $wall = self::wall($company);
        $at = $now;

        for ($step = 0; $step < self::MAX_STEPS; $step++) {
            $open = $window->nextOpening($at, $this->holidays);
            $allowed = $open === null ? null : $wall->nextOpening($open, new NoHolidays);

            if ($allowed === null || $allowed->equalTo($open)) {
                return $allowed;
            }
            $at = $allowed;
        }

        return null;
    }

    /**
     * Začátek posledního úseku před `$before`, ve kterém zahajovaná zpráva smí odejít (průnik
     * okna a zdi, úsek uříznutý v `$before`): poslední otevřené okno před lhůtou. `null`, když
     * za posledních {@see self::LOOKBACK_DAYS} dní žádný úsek nebyl.
     */
    public function lastOpeningBefore(Company $company, CarbonImmutable $before, WorkingHours $window): ?CarbonImmutable
    {
        $wall = self::wall($company);
        $date = $company->timezone->localDate($before);

        for ($day = 0; $day < self::LOOKBACK_DAYS; $day++, $date = $date->previous()) {
            $last = null;
            foreach ($window->on($date, $this->holidays) as [$start, $end]) {
                foreach ($wall->on($date, new NoHolidays) as [$wallStart, $wallEnd]) {
                    $from = max($start, $wallStart);
                    if ($from < min($end, $wallEnd, $before)) {
                        $last = $from;
                    }
                }
            }
            if ($last !== null) {
                return $last;
            }
        }

        return null;
    }

    /**
     * Do kdy zařazovaná zpráva, kterou tiché hodiny drží (zpráva parťáka nebo „Ráno v …“, #465), počká na okno
     * `$window` od `$now`; `null`, když je okno otevřené a zpráva odejde hned. Jediné místo pro zařazení i nový
     * pokus po souhlasu.
     *
     * @throws Rejection `initiation_closed`, když okno do roka nezačne (řemeslník zahajování vypnul)
     */
    public function heldUntil(Company $company, CarbonImmutable $now, WorkingHours $window, ?CarbonImmutable $validUntil): ?CarbonImmutable
    {
        $opensAt = $this->opensAt($company, $now, $window) ?? throw self::initiationClosed();

        return $opensAt > $now ? self::holdUntil($opensAt, $validUntil) : null;
    }

    /** Odmítnutí zprávy, která by nikdy neodešla, protože řemeslník zahajování vypnul: jediné místo kódu i textu. */
    public static function initiationClosed(): Rejection
    {
        return new Rejection(ClaimMessage::INITIATION_CLOSED, 'Řemeslník parťákovi zahajování zpráv vypnul.');
    }

    /**
     * Do kdy zpráva počká: na otevření okna, nejdéle do konce své platnosti. Po ní ji převzetí
     * stáhne, takže zpráva po platnosti nevisí ve frontě jako čekající (review #186, kolo 4, L-4).
     */
    public static function holdUntil(CarbonImmutable $opensAt, ?CarbonImmutable $validUntil): CarbonImmutable
    {
        return $validUntil !== null && $validUntil < $opensAt ? $validUntil : $opensAt;
    }

    /**
     * Kdy zahajovaná zpráva mimo zeď smí odejít: denně 06:00–22:00 času firmy, i ve svátek. Jediné
     * místo zdi; složka myšlení (#225) ji jen ukazuje.
     */
    public static function wall(Company $company): WorkingHours
    {
        return WorkingHours::fromArray($company->timezone, array_fill(1, 7, [[self::WALL_UNTIL, self::WALL_FROM]]));
    }

    /** Nejbližší okamžik od `$from` (včetně), kdy ve firmě není noc podle {@see self::wall()}: ve dne `$from`, v noci ráno. */
    public static function nightOver(Company $company, CarbonImmutable $from): CarbonImmutable
    {
        return self::wall($company)->nextOpening($from, new NoHolidays) ?? $from;
    }
}
