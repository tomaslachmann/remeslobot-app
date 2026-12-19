<?php

namespace App\Domain\Steps;

use App\Domain\Events\EventsServiceProvider;
use App\Domain\Steps\Events\StepRecorded;
use App\Domain\Steps\Events\StepResultChanged;
use App\Domain\Steps\Undo\StepUndos;
use Illuminate\Support\ServiceProvider;

/**
 * Modul deníku parťáka: registruje své typy událostí a registr vrácení kroků ({@see StepUndos}); varianty vrácení
 * registrují moduly, jejichž zápisy vracejí, pod {@see self::UNDOS}.
 */
final class StepsServiceProvider extends ServiceProvider
{
    public const string UNDOS = 'steps.undos';

    public function register(): void
    {
        $this->app->tag([StepRecorded::class, StepResultChanged::class], EventsServiceProvider::TYPES);
        StepUndos::bind($this->app, self::UNDOS);
    }
}
