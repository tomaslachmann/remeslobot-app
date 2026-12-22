<?php

namespace App\Domain\Notebook;

use App\Domain\Events\EventsServiceProvider;
use App\Domain\Notebook\Events\NotebookEntryStateChanged;
use Illuminate\Support\ServiceProvider;

/** Modul Zápisníku (CONTEXT: Zápisník): typy jeho událostí. */
final class NotebookServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([NotebookEntryStateChanged::class], EventsServiceProvider::TYPES);
    }
}
