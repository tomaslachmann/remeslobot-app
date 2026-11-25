<?php

namespace App\Domain\Assistant\Tools;

use App\Domain\Appointments\Calendar\WorkerSchedule;
use App\Domain\Conversation\Blocks\ScheduleSlots;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\TimeRange;
use App\Support\Time\Timezone;

/**
 * Domluvené a čekající termíny řemeslníka, které padnou do času, který právě zapsal jako obsazeno (#313) nebo
 * nepřítomnost (#314). Nic se nepřesouvá ani neruší: model je dostane ve výsledku nástroje a řekne je řemeslníkovi.
 */
final readonly class CalendarCollisions
{
    public function __construct(private WorkerSchedule $schedule) {}

    /** Věta pro výsledek nástroje; prázdná, když v tom čase žádný termín není. */
    public function text(ToolRun $run, string $worker, TimeRange $during, Timezone $timezone): string
    {
        $colliding = CompanyContext::run($run->turn->companyId, fn () => $this->schedule->between($worker, $during, $timezone));
        if ($colliding === []) {
            return '';
        }

        return ' Pozor, v tom čase už jsou tyto termíny (nic jsem nepřesunula ani nezrušila), řekni to řemeslníkovi, ať se rozhodne: '
            .json_encode(ScheduleSlots::forModel($colliding), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
}
