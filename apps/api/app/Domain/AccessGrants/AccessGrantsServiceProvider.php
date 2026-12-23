<?php

namespace App\Domain\AccessGrants;

use App\Domain\AccessGrants\Events\AccessGrantChanged;
use App\Domain\AccessGrants\Kinds\AccessKinds;
use App\Domain\AccessGrants\Kinds\Calendar\CalendarAccess;
use App\Domain\AccessGrants\Kinds\CallForwarding\CallForwardingAccess;
use App\Domain\AccessGrants\Kinds\Contacts\ContactsAccess;
use App\Domain\AccessGrants\Kinds\Notifications\NotificationsAccess;
use App\Domain\Contacts\Access\ContactsPermission;
use App\Domain\Events\EventsServiceProvider;
use Illuminate\Support\ServiceProvider;

/** Modul přístupů (#77): záznam, operace a druhy přístupu jako moduly v registru. */
final class AccessGrantsServiceProvider extends ServiceProvider
{
    public const string KINDS = 'access_grants.kinds';

    public function register(): void
    {
        // Pořadí je pořadí v Účtu: oznámení z seznámení první, pak přístupy, které parťák nabízí.
        $this->app->tag([NotificationsAccess::class, CalendarAccess::class, ContactsAccess::class, CallForwardingAccess::class], self::KINDS);
        AccessKinds::bind($this->app, self::KINDS);
        $this->app->bind(ContactsPermission::class, ContactsAccess::class);
        $this->app->tag([AccessGrantChanged::class], EventsServiceProvider::TYPES);
    }
}
