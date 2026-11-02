<?php

namespace App\Domain\Calendar;

use App\Domain\Calendar\Events\CalendarSettingsChanged;
use App\Domain\Calendar\Survey\Survey;
use App\Domain\Calendar\Work\Work;
use App\Domain\Events\EventsServiceProvider;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;

final class CalendarServiceProvider extends ServiceProvider
{
    public const string SLOT_KINDS = 'calendar.slot_kinds';

    public function register(): void
    {
        $this->app->tag([CalendarSettingsChanged::class], EventsServiceProvider::TYPES);
        $this->app->tag([Survey::class, Work::class], self::SLOT_KINDS);
        $this->app->singleton(SlotKinds::class, function (Application $app): SlotKinds {
            /** @var iterable<SlotKind> $kinds */
            $kinds = $app->tagged(self::SLOT_KINDS);

            return new SlotKinds($kinds);
        });
    }
}
