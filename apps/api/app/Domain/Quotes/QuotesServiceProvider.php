<?php

namespace App\Domain\Quotes;

use App\Domain\Events\EventsServiceProvider;
use App\Domain\Quotes\Events\QuoteAccepted;
use App\Domain\Quotes\Events\QuoteCreated;
use App\Domain\Quotes\Events\QuoteDeclined;
use App\Domain\Quotes\Events\QuoteDraftDeleted;
use App\Domain\Quotes\Events\QuoteEdited;
use App\Domain\Quotes\Events\QuoteSent;
use App\Domain\Quotes\Events\QuoteWithdrawn;
use Illuminate\Support\ServiceProvider;

final class QuotesServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([QuoteCreated::class, QuoteEdited::class, QuoteSent::class, QuoteAccepted::class, QuoteDeclined::class, QuoteWithdrawn::class, QuoteDraftDeleted::class], EventsServiceProvider::TYPES);
    }
}
