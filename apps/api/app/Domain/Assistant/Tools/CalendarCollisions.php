<?php

namespace App\Domain\Assistant\Tools;

use App\Domain\Appointments\Calendar\WorkerSchedule;
use App\Domain\Conversation\Blocks\ScheduleSlots;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\TimeRange;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;

/**
 * Domluvené a čekající termíny řemeslníka, které padnou do času, který právě zapsal jako obsazeno (#313) nebo
 * nepřítomnost (#314). Nic se nepřesouvá ani neruší: model je dostane ve výsledku nástroje a řekne je řemeslníkovi.
 */
final readonly class CalendarCollisions
{
    /** Kolikrát nejvýš se termíny vypíšou modelu; u nepřítomnosti na měsíce by jinak šly stovky řádků se jmény (moje volba, implementace). */
    public const int MAX_LISTED = 20;

    public function __construct(private WorkerSchedule $schedule) {}

    /**
     * Věta pro výsledek nástroje; prázdná, když v tom čase žádný termín není. Počítají se jen části, které ještě
     * neskončily (obsazeno nebo nepřítomnost od dneška se netýká dopolední návštěvy, která už proběhla). Model dostane
     * nejvýš {@see self::MAX_LISTED} nejbližších a vždy celkový počet.
     */
    public function text(ToolRun $run, string $worker, TimeRange $during, Timezone $timezone): string
    {
        $now = CarbonImmutable::now();
        if ($during->end <= $now) {
            return '';
        }
        $upcoming = new TimeRange(max($during->start, $now), $during->end);
        $colliding = CompanyContext::run($run->turn->companyId, fn () => $this->schedule->between($worker, $upcoming, $timezone));
        if ($colliding === []) {
            return '';
        }
        $total = count($colliding);
        $limit = $total > self::MAX_LISTED
            ? sprintf(' Částí termínů je celkem %d, vidíš jen prvních %d nejbližších: zbytek řekni řemeslníkovi jen počtem.', $total, self::MAX_LISTED)
            : '';

        return ' Pozor, v tom čase už jsou tyto termíny (nic jsem nepřesunula ani nezrušila), řekni to řemeslníkovi, ať se rozhodne:'.$limit.' '
            .json_encode(ScheduleSlots::forModel(array_slice($colliding, 0, self::MAX_LISTED)), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
}
