<?php

namespace App\Domain\Steps;

use App\Domain\Events\EventsServiceProvider;
use App\Domain\Steps\Events\StepRecorded;
use App\Domain\Steps\Events\StepResultChanged;
use Illuminate\Support\ServiceProvider;

/**
 * Modul deníku parťáka: registruje své typy událostí.
 */
final class StepsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([StepRecorded::class, StepResultChanged::class], EventsServiceProvider::TYPES);
    }
}
