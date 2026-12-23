<?php

namespace App\Domain\Assistant\PersonErasure;

use App\Domain\Events\EventsServiceProvider;
use Illuminate\Support\ServiceProvider;

/** Výmaz člověka nad daty parťáka (#298): deník maže po potvrzeném výmazu konzument {@see ErasedPersonLog}. */
final class AssistantErasureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([ErasedPersonLog::class], EventsServiceProvider::CONSUMERS);
    }
}
