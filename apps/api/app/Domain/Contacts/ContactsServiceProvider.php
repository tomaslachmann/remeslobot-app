<?php

namespace App\Domain\Contacts;

use App\Domain\Contacts\Events\ContactsChanged;
use App\Domain\Events\EventsServiceProvider;
use Illuminate\Support\ServiceProvider;

final class ContactsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([ContactsChanged::class], EventsServiceProvider::TYPES);
    }
}
