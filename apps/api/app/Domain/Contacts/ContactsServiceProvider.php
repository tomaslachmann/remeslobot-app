<?php

namespace App\Domain\Contacts;

use App\Domain\Contacts\Events\ContactsChanged;
use App\Domain\Events\EventsServiceProvider;
use Illuminate\Support\ServiceProvider;

final class ContactsServiceProvider extends ServiceProvider
{
    public const string CLASSIFICATIONS = 'contacts.classifications';

    public function register(): void
    {
        $this->app->tag([
            Classification\Rules\Private\PrivateContact::class,
            Classification\Rules\Work\WorkContact::class,
            Classification\Rules\Unknown\UnknownContact::class,
        ], self::CLASSIFICATIONS);
        Contacts::bind($this->app, self::CLASSIFICATIONS);
        $this->app->tag([ContactsChanged::class], EventsServiceProvider::TYPES);
    }
}
