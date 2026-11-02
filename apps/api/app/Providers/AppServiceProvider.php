<?php

namespace App\Providers;

use App\Support\Time\DatabaseHolidayCalendar;
use App\Support\Time\HolidayCalendar;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Scoped: načtené svátky se zahodí po každém požadavku i jobu (DatabaseHolidayCalendar).
        $this->app->scoped(HolidayCalendar::class, DatabaseHolidayCalendar::class);
    }

    public function boot(): void
    {
        //
    }
}
