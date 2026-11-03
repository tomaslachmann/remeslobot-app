<?php

namespace App\Domain\Appointments\Booking;

use App\Domain\Actions\Rejection;
use App\Domain\Calendar\CalendarSettings;
use App\Domain\Company\Company;
use App\Support\Time\HolidayCalendar;
use App\Support\Time\LocalTime;
use App\Support\Time\WorkingDays;
use App\Support\Time\WorkingHours;
use Carbon\CarbonImmutable;

/**
 * Lhůta na potvrzení čekajícího termínu: 12:00 dalšího pracovního dne firmy (rozhodnutí
 * zakladatele 1 a 6 v #27). Pracovní den je den, kdy má firma podle nastavení kalendáře
 * pracovní dobu a není svátek (pátek večer → pondělí 12:00). Že rozhoduje firemní pracovní doba,
 * ne přepsání člena, je moje rozhodnutí (implementace).
 */
final readonly class HoldDeadline
{
    private const string NOON = '12:00';

    public function __construct(private HolidayCalendar $holidays) {}

    /**
     * @throws Rejection `calendar_not_configured`, `no_working_day`
     */
    public function after(CarbonImmutable $now): CarbonImmutable
    {
        $settings = CalendarSettings::query()->first()
            ?? throw new Rejection('calendar_not_configured', 'Firma ještě nemá nastavenou pracovní dobu.');
        $timezone = Company::current()->timezone;
        $hours = WorkingHours::fromArray($timezone, $settings->working_hours);
        $day = WorkingDays::next($hours, $timezone->localDate($now), $this->holidays)
            ?? throw new Rejection('no_working_day', 'Firma nemá v pracovní době žádný pracovní den, termín nemá kdo potvrdit.');

        return $timezone->day($day)->occurrences(LocalTime::fromString(self::NOON))[0];
    }
}
