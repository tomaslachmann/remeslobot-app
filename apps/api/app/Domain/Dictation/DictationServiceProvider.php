<?php

namespace App\Domain\Dictation;

use App\Domain\Dictation\PersonErasure\DictationsErasureStep;
use App\Domain\People\PeopleServiceProvider;
use Illuminate\Support\ServiceProvider;

/** Krok výmazu člověka pro diktáty ({@see DictationsErasureStep}). */
final class DictationServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([DictationsErasureStep::class], PeopleServiceProvider::ERASURE_STEPS);
    }
}
