<?php

namespace App\Domain\Assistant\PersonErasure;

use App\Domain\Events\EventsServiceProvider;
use App\Domain\People\PeopleServiceProvider;
use Illuminate\Support\ServiceProvider;

/**
 * Výmaz člověka nad daty parťáka (#298): shrnutí a hledání maže krok výmazu {@see DerivedTextErasureStep} v jeho
 * transakci, deník po potvrzeném výmazu konzument {@see ErasedPersonLog}. Krok nad daty jednoho režimu (podněty
 * a rozhodnutí Hlídače) registruje jeho vlastní provider.
 */
final class AssistantErasureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([DerivedTextErasureStep::class], PeopleServiceProvider::ERASURE_STEPS);
        $this->app->tag([ErasedPersonLog::class], EventsServiceProvider::CONSUMERS);
    }
}
