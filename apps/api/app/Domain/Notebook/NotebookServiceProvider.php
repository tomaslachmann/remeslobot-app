<?php

namespace App\Domain\Notebook;

use App\Domain\Events\EventsServiceProvider;
use App\Domain\Notebook\Events\NotebookEntryStateChanged;
use App\Domain\Notebook\PersonErasure\NotebookErasureStep;
use App\Domain\People\PeopleServiceProvider;
use Illuminate\Support\ServiceProvider;

/** Modul Zápisníku (CONTEXT: Zápisník): typy jeho událostí a krok výmazu člověka. */
final class NotebookServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([NotebookEntryStateChanged::class], EventsServiceProvider::TYPES);
        $this->app->tag([NotebookErasureStep::class], PeopleServiceProvider::ERASURE_STEPS);
    }
}
