<?php

namespace App\Domain\Assistant\Tools;

use App\Domain\Appointments\Calendar\AppointmentParts;
use App\Domain\Appointments\Calendar\WorkerSchedule;
use App\Domain\Conversation\Blocks\ScheduleSlots;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\TimeRange;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;

/**
 * Domluvené a čekající termíny řemeslníka, které padnou do času, který právě zapsal jako obsazeno (#313) nebo
 * nepřítomnost (#314): model je dostane ve výsledku nástroje a řekne je řemeslníkovi. Jejich přesun řeší `CollidingMoves`.
 *
 * @phpstan-import-type CalendarPart from AppointmentParts
 */
final readonly class CalendarCollisions
{
    /** Kolikrát nejvýš se termíny vypíšou modelu; u nepřítomnosti na měsíce by jinak šly stovky řádků se jmény (moje volba, implementace). */
    public const int MAX_LISTED = 20;

    public function __construct(private WorkerSchedule $schedule) {}

    /**
     * Části termínů v čase `$during`, které ještě neskončily (obsazeno nebo nepřítomnost od dneška se netýká dopolední
     * návštěvy, která už proběhla), v pořadí začátku.
     *
     * @return list<CalendarPart>
     */
    public function parts(ToolRun $run, TimeRange $during, Timezone $timezone): array
    {
        $now = CarbonImmutable::now();
        if ($during->end <= $now) {
            return [];
        }

        return CompanyContext::run($run->turn->companyId, fn (): array => $this->schedule->between(TradesmanCalendar::worker($run), new TimeRange(max($during->start, $now), $during->end), $timezone));
    }

    /**
     * Věta s termíny pro výsledek nástroje; prázdná, když v tom čase žádný není. Model dostane nejvýš
     * {@see self::MAX_LISTED} nejbližších a vždy celkový počet. Co se s nimi stalo, věta neříká: to ví až návrh přesunu
     * (review #2326 S2).
     *
     * @param  list<CalendarPart>  $parts
     */
    public static function text(array $parts): string
    {
        if ($parts === []) {
            return '';
        }
        $total = count($parts);
        $limit = $total > self::MAX_LISTED
            ? sprintf(' Částí termínů je celkem %d, vidíš jen prvních %d nejbližších: zbytek řekni řemeslníkovi jen počtem.', $total, self::MAX_LISTED)
            : '';

        return ' Pozor, v tom čase už jsou tyto termíny:'.$limit.' '
            .json_encode(ScheduleSlots::forModel(array_slice($parts, 0, self::MAX_LISTED)), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
}
