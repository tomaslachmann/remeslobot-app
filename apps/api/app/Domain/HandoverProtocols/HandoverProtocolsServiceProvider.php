<?php

namespace App\Domain\HandoverProtocols;

use App\Domain\Events\EventsServiceProvider;
use App\Domain\Files\FilesServiceProvider;
use App\Domain\HandoverProtocols\Events\HandoverProtocolDiscarded;
use App\Domain\HandoverProtocols\Events\HandoverProtocolDrafted;
use App\Domain\HandoverProtocols\Events\HandoverProtocolEdited;
use App\Domain\HandoverProtocols\Events\HandoverProtocolPdfRendered;
use App\Domain\HandoverProtocols\Events\HandoverProtocolPdfRenderFailed;
use App\Domain\HandoverProtocols\Files\Retention\HandoverPdfRetention;
use Illuminate\Support\ServiceProvider;

/** Modul předávacího protokolu (CONTEXT: Předávací protokol, #279): typy událostí protokolu a uchování jeho PDF (#1952). */
final class HandoverProtocolsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([
            HandoverProtocolDrafted::class, HandoverProtocolEdited::class, HandoverProtocolDiscarded::class,
            HandoverProtocolPdfRendered::class, HandoverProtocolPdfRenderFailed::class,
        ], EventsServiceProvider::TYPES);
        $this->app->tag([HandoverPdfRetention::class], FilesServiceProvider::RETENTION_CLASSES);
    }
}
