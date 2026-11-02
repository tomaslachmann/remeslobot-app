<?php

namespace App\Domain\Calendar;

use App\Domain\Calendar\Events\CalendarSettingsChanged;
use App\Domain\Calendar\Events\MemberWorkingHoursChanged;
use App\Domain\Events\EventsServiceProvider;
use Illuminate\Support\ServiceProvider;

final class CalendarServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([CalendarSettingsChanged::class, MemberWorkingHoursChanged::class], EventsServiceProvider::TYPES);
    }
}
