<?php

namespace App\Domain\HandoverProtocols;

use App\Domain\Events\EventsServiceProvider;
use App\Domain\HandoverProtocols\Events\HandoverProtocolDiscarded;
use App\Domain\HandoverProtocols\Events\HandoverProtocolDrafted;
use App\Domain\HandoverProtocols\Events\HandoverProtocolEdited;
use Illuminate\Support\ServiceProvider;

/** Modul předávacího protokolu (CONTEXT: Předávací protokol, #279): typy událostí protokolu. */
final class HandoverProtocolsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([HandoverProtocolDrafted::class, HandoverProtocolEdited::class, HandoverProtocolDiscarded::class], EventsServiceProvider::TYPES);
    }
}
