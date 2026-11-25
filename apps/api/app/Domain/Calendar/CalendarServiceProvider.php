<?php

namespace App\Domain\Calendar;

use App\Domain\Calendar\Events\AbsenceRecorded;
use App\Domain\Calendar\Events\BusyTimeRecorded;
use App\Domain\Calendar\Events\CalendarSettingsChanged;
use App\Domain\Calendar\Events\MemberWorkingHoursChanged;
use App\Domain\Calendar\Sources\AbsenceSource;
use App\Domain\Calendar\Sources\BusyTimeSource;
use App\Domain\Calendar\Stored\Absence\StoredAbsences;
use App\Domain\Calendar\Stored\BusyTime\StoredBusyTimes;
use App\Domain\Events\EventsServiceProvider;
use Illuminate\Support\ServiceProvider;

/**
 * Kalendář: typy událostí a soukromé zdroje člena z databáze (#603). S nimi je kalendář napojený
 * ({@see CompanyCalendar::connected()}); co do tabulek zapisují věty řemeslníka, řeší #313 a #314,
 * vnější kalendáře #311 a #312.
 */
final class CalendarServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([CalendarSettingsChanged::class, MemberWorkingHoursChanged::class, BusyTimeRecorded::class, AbsenceRecorded::class], EventsServiceProvider::TYPES);
        $this->app->bind(BusyTimeSource::class, StoredBusyTimes::class);
        $this->app->bind(AbsenceSource::class, StoredAbsences::class);
    }
}
