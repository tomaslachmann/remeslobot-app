<?php

namespace App\Domain\Memories;

use App\Domain\Events\EventsServiceProvider;
use App\Domain\Memories\Events\MemoryForgotten;
use App\Domain\Memories\Events\MemoryRemembered;
use Illuminate\Support\ServiceProvider;

/**
 * Modul paměti (CONTEXT: Paměť): zápis, oprava a zapomenutí (#284).
 *
 * Řemeslník ji Báře říká v rozhovoru nástrojem `remember` (#872). TODO(#873): paměť z poznámky od zákazníka.
 * TODO(#285): vybavování podle režimu a zapomenutí větou v rozhovoru.
 */
final class MemoriesServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([MemoryRemembered::class, MemoryForgotten::class], EventsServiceProvider::TYPES);
    }
}
