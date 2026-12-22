<?php

namespace App\Domain\HandoverProtocols;

use App\Domain\Events\EventsServiceProvider;
use App\Domain\Files\FilesServiceProvider;
use App\Domain\HandoverProtocols\Events\HandoverProtocolDiscarded;
use App\Domain\HandoverProtocols\Events\HandoverProtocolDrafted;
use App\Domain\HandoverProtocols\Events\HandoverProtocolEdited;
use App\Domain\HandoverProtocols\Events\HandoverProtocolPdfRendered;
use App\Domain\HandoverProtocols\Events\HandoverProtocolPdfRenderFailed;
use App\Domain\HandoverProtocols\Events\HandoverProtocolSigned;
use App\Domain\HandoverProtocols\Files\Retention\HandoverPdfRetention;
use App\Domain\HandoverProtocols\Messages\HandoverSignedSubject;
use App\Domain\HandoverProtocols\Messages\HandoverSignedTemplate;
use App\Domain\HandoverProtocols\Messages\SendSignedHandoverProtocols;
use App\Domain\HandoverProtocols\Pdf\RenderSignedHandoverProtocols;
use App\Domain\HandoverProtocols\PersonErasure\HandoverProtocolsErasureStep;
use App\Domain\HandoverProtocols\Signing\HandoverSignatureRetention;
use App\Domain\People\PeopleServiceProvider;
use App\Domain\Rooms\RoomsServiceProvider;
use Illuminate\Support\ServiceProvider;

/** Modul předávacího protokolu (CONTEXT: Předávací protokol, #279): typy událostí protokolu, uchování podpisu a PDF, render PDF po podpisu (#1952) a zpráva zákazníkovi s odkazem do portálu, až je PDF hotové (#1579). */
final class HandoverProtocolsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([
            HandoverProtocolDrafted::class, HandoverProtocolEdited::class, HandoverProtocolDiscarded::class, HandoverProtocolSigned::class,
            HandoverProtocolPdfRendered::class, HandoverProtocolPdfRenderFailed::class,
        ], EventsServiceProvider::TYPES);
        $this->app->tag([HandoverSignatureRetention::class, HandoverPdfRetention::class], FilesServiceProvider::RETENTION_CLASSES);
        $this->app->tag([RenderSignedHandoverProtocols::class, SendSignedHandoverProtocols::class], EventsServiceProvider::CONSUMERS);
        $this->app->tag([HandoverSignedTemplate::class], RoomsServiceProvider::TEMPLATES);
        $this->app->tag([HandoverSignedSubject::class], RoomsServiceProvider::TEMPLATE_SUBJECTS);
        $this->app->tag([HandoverProtocolsErasureStep::class], PeopleServiceProvider::ERASURE_STEPS);
    }
}
