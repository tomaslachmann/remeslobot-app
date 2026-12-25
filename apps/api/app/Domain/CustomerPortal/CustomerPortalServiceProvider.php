<?php

namespace App\Domain\CustomerPortal;

use App\Domain\CustomerPortal\Appointments\Steps\Cancel\CancelStep;
use App\Domain\CustomerPortal\Appointments\Steps\Confirm\ConfirmStep;
use App\Domain\CustomerPortal\Appointments\Steps\Move\MoveStep;
use App\Domain\CustomerPortal\Appointments\Steps\Pick\PickStep;
use App\Domain\CustomerPortal\Documents\PortalDocuments;
use App\Domain\CustomerPortal\Events\PortalLinkIssued;
use App\Domain\CustomerPortal\Events\PortalLinkRevoked;
use App\Domain\CustomerPortal\Handovers\PortalHandovers;
use App\Domain\CustomerPortal\Messages\DerivedLinkTokens;
use App\Domain\CustomerPortal\Messages\PortalMessageLink;
use App\Domain\CustomerPortal\Openings\Documents\DocumentOpened;
use App\Domain\CustomerPortal\Openings\Documents\DocumentOpening;
use App\Domain\CustomerPortal\Openings\PortalOpenings;
use App\Domain\CustomerPortal\Openings\Quotes\QuoteOpened;
use App\Domain\CustomerPortal\Openings\Quotes\QuoteOpening;
use App\Domain\CustomerPortal\Papers\PortalPapers;
use App\Domain\CustomerPortal\Pdf\PortalPdf;
use App\Domain\CustomerPortal\PersonErasure\PortalLinksErasureStep;
use App\Domain\CustomerPortal\PersonMerge\PortalLinksMergeStep;
use App\Domain\CustomerPortal\Quotes\PortalQuotePdfs;
use App\Domain\CustomerPortal\Quotes\Steps\Accept\AcceptStep;
use App\Domain\CustomerPortal\Quotes\Steps\Ask\AskStep;
use App\Domain\CustomerPortal\Quotes\Steps\Decline\DeclineStep;
use App\Domain\CustomerPortal\Sharing\Documents\SharedDocument;
use App\Domain\CustomerPortal\Sharing\Handovers\SharedHandover;
use App\Domain\CustomerPortal\Sharing\Quotes\SharedQuote;
use App\Domain\CustomerPortal\Sharing\SharedRecord;
use App\Domain\CustomerPortal\Steps\PortalSteps;
use App\Domain\Documents\DocumentsServiceProvider;
use App\Domain\Documents\Story\Sources\DocumentEventSource;
use App\Domain\Events\EventLog;
use App\Domain\Events\EventsServiceProvider;
use App\Domain\People\PeopleServiceProvider;
use App\Domain\Rooms\RoomsServiceProvider;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;

/**
 * Modul portálu (CONTEXT: Portál): odkazy do portálu, jejich události, krok sloučení lidí, kroky
 * ze stránky portálu, druhy předmětů, jejichž otevření se zapisuje („otevřel“, #278), druhy záznamů s PDF ke stažení
 * (doklad #278, předávací protokol #1579, nabídka #2009, dokument #2288) a odkaz do portálu ve zprávě (#277).
 */
final class CustomerPortalServiceProvider extends ServiceProvider
{
    /** Kroky ze stránky portálu ({@see PortalSteps}). */
    public const string STEPS = 'customer_portal.steps';

    /** Druhy předmětů s událostí „otevřel“ ({@see PortalOpenings}). */
    public const string OPENINGS = 'customer_portal.openings';

    /** Druhy záznamů s PDF ke stažení ze stránky portálu ({@see PortalPdf}). */
    public const string PDFS = 'customer_portal.pdfs';

    /** Druhy záznamů, ke kterým si řemeslník vyžádá odkaz do portálu ke sdílení ({@see SharedRecord}). */
    public const string SHARED_RECORDS = 'customer_portal.shared_records';

    public function register(): void
    {
        $this->app->tag([ConfirmStep::class, CancelStep::class, MoveStep::class, PickStep::class, AskStep::class, AcceptStep::class, DeclineStep::class], self::STEPS);
        PortalSteps::bind($this->app, self::STEPS);
        $this->app->tag([DocumentOpening::class, QuoteOpening::class], self::OPENINGS);
        PortalOpenings::bind($this->app, self::OPENINGS);
        $this->app->tag([PortalDocuments::class, PortalHandovers::class, PortalQuotePdfs::class, PortalPapers::class], self::PDFS);
        $this->app->tag([SharedDocument::class, SharedQuote::class, SharedHandover::class], self::SHARED_RECORDS);
        // „Otevřel“ v příběhu dokladu (#1511): první otevření stránky dokladu v portálu.
        $this->app->bind(DocumentsServiceProvider::STORY_SOURCES.'.opened', fn (Application $app) => new DocumentEventSource($app->make(EventLog::class), 'opened', DocumentOpened::class));
        $this->app->tag([DocumentsServiceProvider::STORY_SOURCES.'.opened'], DocumentsServiceProvider::STORY_SOURCES);
        $this->app->tag([PortalLinksMergeStep::class], PeopleServiceProvider::MERGE_STEPS);
        $this->app->tag([PortalLinksErasureStep::class], PeopleServiceProvider::ERASURE_STEPS);
        $this->app->tag([PortalMessageLink::class], RoomsServiceProvider::LINKS);
        $this->app->tag([PortalLinkIssued::class, PortalLinkRevoked::class, DocumentOpened::class, QuoteOpened::class], EventsServiceProvider::TYPES);
    }

    public function boot(): void
    {
        // Ve výrobě vlastní klíč odkazů ve zprávách, ne vazba na APP_KEY (dodatek ADR 0047): chyba hned při startu.
        // Jen nastavená aplikace (s APP_KEY): `composer install` při sestavení obrazu nebo v CI běží ještě bez `.env`,
        // a tedy jako `production`.
        if ($this->app->isProduction() && is_string(config('app.key')) && config('app.key') !== '') {
            DerivedLinkTokens::assertConfigured();
        }
    }
}
