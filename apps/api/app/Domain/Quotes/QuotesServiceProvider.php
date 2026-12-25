<?php

namespace App\Domain\Quotes;

use App\Domain\Events\EventsServiceProvider;
use App\Domain\Files\FilesServiceProvider;
use App\Domain\Jobs\JobsServiceProvider;
use App\Domain\People\PeopleServiceProvider;
use App\Domain\Quotes\Events\QuoteAccepted;
use App\Domain\Quotes\Events\QuoteCreated;
use App\Domain\Quotes\Events\QuoteDeclined;
use App\Domain\Quotes\Events\QuoteDraftDeleted;
use App\Domain\Quotes\Events\QuoteEditDiscarded;
use App\Domain\Quotes\Events\QuoteEdited;
use App\Domain\Quotes\Events\QuotePdfRendered;
use App\Domain\Quotes\Events\QuotePdfRenderFailed;
use App\Domain\Quotes\Events\QuoteSent;
use App\Domain\Quotes\Events\QuoteWithdrawn;
use App\Domain\Quotes\Files\Retention\QuotePdfRetention;
use App\Domain\Quotes\JobStatus\DeclineQuotesOfLostJob;
use App\Domain\Quotes\Messages\AcceptLink\QuoteAcceptLinkSubject;
use App\Domain\Quotes\Messages\AcceptLink\QuoteAcceptLinkTemplate;
use App\Domain\Quotes\Messages\FollowUp\QuoteFollowUpSubject;
use App\Domain\Quotes\Messages\FollowUp\QuoteFollowUpTemplate;
use App\Domain\Quotes\Messages\Outdated\OutdatedQuoteNotices;
use App\Domain\Quotes\Messages\Sent\QuoteSentAttachment;
use App\Domain\Quotes\Messages\Sent\QuoteSentSubject;
use App\Domain\Quotes\Messages\Sent\QuoteSentTemplate;
use App\Domain\Quotes\Pdf\RenderSentQuotes;
use App\Domain\Quotes\PersonErasure\QuotesErasureStep;
use App\Domain\Quotes\Rechecks\StillAwaiting\QuoteStillAwaitingRecheck;
use App\Domain\Rooms\RoomsServiceProvider;
use Illuminate\Support\ServiceProvider;

final class QuotesServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([QuoteCreated::class, QuoteEdited::class, QuoteSent::class, QuoteAccepted::class, QuoteDeclined::class, QuoteWithdrawn::class, QuoteDraftDeleted::class, QuoteEditDiscarded::class,
            QuotePdfRendered::class, QuotePdfRenderFailed::class], EventsServiceProvider::TYPES);
        $this->app->tag([QuotePdfRetention::class], FilesServiceProvider::RETENTION_CLASSES);
        $this->app->tag([RenderSentQuotes::class, OutdatedQuoteNotices::class], EventsServiceProvider::CONSUMERS);
        $this->app->tag([QuoteSentTemplate::class, QuoteAcceptLinkTemplate::class, QuoteFollowUpTemplate::class], RoomsServiceProvider::TEMPLATES);
        $this->app->tag([QuoteSentSubject::class, QuoteAcceptLinkSubject::class, QuoteFollowUpSubject::class], RoomsServiceProvider::TEMPLATE_SUBJECTS);
        $this->app->tag([QuoteStillAwaitingRecheck::class], RoomsServiceProvider::RECHECKS);
        $this->app->tag([QuoteSentAttachment::class], RoomsServiceProvider::TEMPLATE_ATTACHMENTS);
        $this->app->tag([DeclineQuotesOfLostJob::class], JobsServiceProvider::STATUS_FOLLOWERS);
        $this->app->tag([QuotesErasureStep::class], PeopleServiceProvider::ERASURE_STEPS);
    }
}
