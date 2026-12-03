<?php

namespace App\Domain\Appointments\Booking;

use App\Domain\Actions\Rejection;
use App\Domain\Calendar\CalendarSettings;
use App\Domain\Company\Company;
use App\Support\Time\HolidayCalendar;
use App\Support\Time\LocalDate;
use App\Support\Time\LocalTime;
use App\Support\Time\WorkingDays;
use App\Support\Time\WorkingHours;
use Carbon\CarbonImmutable;

/**
 * Lhůta na potvrzení času z kalendáře, jediná definice (zakladatel 3. 12. 2026: „nadefinovat spravne
 * jednou misto lepit vyjimky“). Čtou ji podržení, návrh jiného času i přesun ({@see OfferedTimes}),
 * výpisy volných časů a jiné časy ({@see AlternativeSlots}).
 *
 * - Běžná lhůta je 12:00 dalšího pracovního dne firmy (rozhodnutí zakladatele 1 a 6 v #27). Pracovní den
 *   je den, kdy má firma podle nastavení kalendáře pracovní dobu a není svátek (pátek večer → pondělí 12:00).
 *   Že rozhoduje firemní pracovní doba, ne přepsání člena, je moje rozhodnutí (implementace).
 * - Čas, který čeká na potvrzení, má lhůtu běžnou, nejpozději ale večer před termínem: 18:00 kalendářního dne
 *   před první částí (#714, zakladatel 8. 11. 2026: „Do večera před termínem (Recommended)“; zakladatel 3. 12. 2026
 *   výběrem: „Večer před termínem (Doporučeno)“, pondělní termín → neděle 18:00). Nabídnout a podržet ho jde,
 *   jen když do toho večera zbývá víc než rezerva (zakladatel 3. 12. 2026 výběrem: „Rezerva 2 hodiny
 *   (Doporučeno)“, řemeslník má vždy aspoň dvě hodiny). Běžná lhůta je vždy až zítra, takže rozhoduje večer
 *   před termínem: dnešní čas nikdy, zítřejší jen do 16:00, pak až pozítří. Nerozlišuje se, jestli Bára čas
 *   zákazníkovi dřív nabídla.
 * - Strop i rezerva platí i pro návrh jiného času, který čeká na zákazníka (`ProposeAppointmentTime`): jedna mez
 *   pro všechno z kalendáře. To je rozhodnutí orchestrátora (3. 12. 2026), ne zakladatele.
 * - Čas, který na potvrzení nečeká (parťák s povolenou oblastí, zakladatel 3. 11. 2026: „Rovnou domluvený“),
 *   večer před termínem ani rezerva neodmítá; po večeru je lhůta běžná. Dnešek se z kalendáře nedomlouvá ani tak: začátek
 *   nejdřív zítra 00:00. To je rozhodnutí orchestrátora (3. 12. 2026), ne zakladatele.
 */
final readonly class HoldDeadline
{
    private const string NOON = '12:00';

    /** Večer před termínem; změna jedním řádkem. */
    private const string EVENING = '18:00';

    /** Kolik hodin před večerem před termínem se čas čekající na potvrzení přestane nabízet. */
    private const int RESERVE_HOURS = 2;

    private const string TODAY = 'Takový čas se nenabízí: z kalendáře se nedomlouvá dnešek ani čas, který už je pryč. Dřívější čas domluví řemeslník.';

    private const string TOO_LATE = 'Ten čas se už do večera před termínem nestihne ověřit.';

    public function __construct(private HolidayCalendar $holidays) {}

    /**
     * Běžná lhůta: 12:00 dalšího pracovního dne firmy od `$now`.
     *
     * @throws Rejection `calendar_not_configured`, `no_working_day`
     */
    public function regular(CarbonImmutable $now): CarbonImmutable
    {
        $settings = CalendarSettings::query()->first()
            ?? throw new Rejection('calendar_not_configured', 'Firma ještě nemá nastavenou pracovní dobu.');
        $timezone = Company::current()->timezone;
        $hours = WorkingHours::fromArray($timezone, $settings->working_hours);
        $day = WorkingDays::next($hours, $timezone->localDate($now), $this->holidays)
            ?? throw new Rejection('no_working_day', 'Firma nemá v pracovní době žádný pracovní den, termín nemá kdo potvrdit.');

        return $timezone->day($day)->occurrences(LocalTime::fromString(self::NOON))[0];
    }

    /**
     * Nejdřívější začátek času z kalendáře: začátek prvního dne od zítřka, do jehož večera před zbývá víc než
     * rezerva (zítra 00:00 před 16:00, jinak pozítří 00:00), u času, který na potvrzení nečeká, zítra 00:00.
     */
    public function earliestStart(CarbonImmutable $now, bool $awaitsConfirmation = true): CarbonImmutable
    {
        $timezone = Company::current()->timezone;
        $day = $timezone->localDate($now)->next();
        while ($awaitsConfirmation && $this->eveningBefore($day)->subHours(self::RESERVE_HOURS) <= $now) {
            $day = $day->next();
        }

        return $timezone->days($day, $day)->start;
    }

    /**
     * Lhůta na potvrzení času `$times` od `$now`; čas, který začíná před {@see self::earliestStart()}, se odmítne.
     *
     * @throws Rejection `before_hold_deadline`, `calendar_not_configured`, `no_working_day`
     */
    public function confirmBy(AppointmentTimes $times, CarbonImmutable $now, bool $awaitsConfirmation = true): CarbonImmutable
    {
        $earliest = $this->earliestStart($now, $awaitsConfirmation);
        if ($times->ranges()[0]->start < $earliest) {
            $today = Company::current()->timezone->localDate($now);
            $reason = $times->days[0][1]->compare($today) > 0 ? self::TOO_LATE : self::TODAY;

            throw new Rejection('before_hold_deadline', $reason, ['earliest_start' => $earliest->toIso8601String()]);
        }
        $regular = $this->regular($now);
        $capped = min($regular, $this->eveningBefore($times->days[0][1]));

        // Čas, který nečeká, má po večeru před termínem běžnou lhůtu; do té doby stejnou jako čekající,
        // protože srážka ho může vrátit do čekání (podržení s povolenou oblastí, {@see OfferedTimes}).
        return $capped > $now ? $capped : $regular;
    }

    /** 18:00 v pásmu firmy kalendářní den před dnem `$day`. */
    private function eveningBefore(LocalDate $day): CarbonImmutable
    {
        return Company::current()->timezone->day($day->previous())->occurrences(LocalTime::fromString(self::EVENING))[0];
    }
}
