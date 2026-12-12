<?php

namespace App\Domain\HandoverProtocols;

use App\Domain\Events\EventsServiceProvider;
use App\Domain\Files\FilesServiceProvider;
use App\Domain\HandoverProtocols\Events\HandoverProtocolDiscarded;
use App\Domain\HandoverProtocols\Events\HandoverProtocolDrafted;
use App\Domain\HandoverProtocols\Events\HandoverProtocolEdited;
use App\Domain\HandoverProtocols\Events\HandoverProtocolSigned;
use App\Domain\HandoverProtocols\Signing\HandoverSignatureRetention;
use Illuminate\Support\ServiceProvider;

/** Modul předávacího protokolu (CONTEXT: Předávací protokol, #279): typy událostí protokolu a uchování podpisu. */
final class HandoverProtocolsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([
            HandoverProtocolDrafted::class, HandoverProtocolEdited::class, HandoverProtocolDiscarded::class, HandoverProtocolSigned::class,
        ], EventsServiceProvider::TYPES);
        $this->app->tag([HandoverSignatureRetention::class], FilesServiceProvider::RETENTION_CLASSES);
    }
}
