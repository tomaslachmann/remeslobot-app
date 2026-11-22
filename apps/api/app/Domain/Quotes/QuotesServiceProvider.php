<?php

namespace App\Domain\Quotes;

use App\Domain\Events\EventsServiceProvider;
use App\Domain\Quotes\Events\QuoteAccepted;
use App\Domain\Quotes\Events\QuoteCreated;
use App\Domain\Quotes\Events\QuoteEdited;
use App\Domain\Quotes\Events\QuoteSent;
use Illuminate\Support\ServiceProvider;

final class QuotesServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([QuoteCreated::class, QuoteEdited::class, QuoteSent::class, QuoteAccepted::class], EventsServiceProvider::TYPES);
    }
}
