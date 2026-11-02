<?php

namespace App\Domain\Calendar;

use App\Domain\Calendar\AvailabilityKinds\AvailabilityKind;
use App\Domain\Calendar\AvailabilityKinds\AvailabilityKinds;
use App\Domain\Calendar\AvailabilityKinds\Survey\SurveyAvailability;
use App\Domain\Calendar\AvailabilityKinds\Work\WorkAvailability;
use App\Domain\Calendar\Events\CalendarSettingsChanged;
use App\Domain\Events\EventsServiceProvider;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;

final class CalendarServiceProvider extends ServiceProvider
{
    public const string AVAILABILITY_KINDS = 'calendar.availability_kinds';

    public function register(): void
    {
        $this->app->tag([CalendarSettingsChanged::class], EventsServiceProvider::TYPES);
        $this->app->tag([SurveyAvailability::class, WorkAvailability::class], self::AVAILABILITY_KINDS);
        $this->app->singleton(AvailabilityKinds::class, function (Application $app): AvailabilityKinds {
            /** @var iterable<AvailabilityKind> $kinds */
            $kinds = $app->tagged(self::AVAILABILITY_KINDS);

            return new AvailabilityKinds($kinds);
        });
    }
}
