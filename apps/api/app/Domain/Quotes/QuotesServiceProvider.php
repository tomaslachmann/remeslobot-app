<?php

namespace App\Domain\Quotes;

use App\Domain\Events\EventsServiceProvider;
use App\Domain\Proposals\Commands\QuoteMessage\QuoteMessageCommand;
use App\Domain\Proposals\ProposalsServiceProvider;
use App\Domain\Quotes\Events\QuoteAccepted;
use App\Domain\Quotes\Events\QuoteCreated;
use App\Domain\Quotes\Events\QuoteDeclined;
use App\Domain\Quotes\Events\QuoteDraftDeleted;
use App\Domain\Quotes\Events\QuoteEdited;
use App\Domain\Quotes\Events\QuoteSent;
use App\Domain\Quotes\Events\QuoteWithdrawn;
use App\Domain\Quotes\Messages\Sent\QuoteSentTemplate;
use App\Domain\Rooms\RoomsServiceProvider;
use Illuminate\Support\ServiceProvider;

final class QuotesServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([QuoteCreated::class, QuoteEdited::class, QuoteSent::class, QuoteAccepted::class, QuoteDeclined::class, QuoteWithdrawn::class, QuoteDraftDeleted::class], EventsServiceProvider::TYPES);
        $this->app->tag([QuoteSentTemplate::class], RoomsServiceProvider::TEMPLATES);
        $this->app->tag([QuoteMessageCommand::class], ProposalsServiceProvider::COMMANDS);
    }
}
