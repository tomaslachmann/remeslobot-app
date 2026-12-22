<?php

namespace App\Domain\Contacts;

use App\Domain\Contacts\Classification\ContactClassifier;
use App\Domain\Contacts\Classification\Rules\Private\PrivateContact;
use App\Domain\Contacts\Classification\Rules\Unknown\UnknownContact;
use App\Domain\Contacts\Classification\Rules\Work\WorkContact;
use App\Domain\Contacts\Events\ContactsChanged;
use App\Domain\Contacts\PersonErasure\ContactsErasureStep;
use App\Domain\Contacts\PersonMerge\ContactsMergeStep;
use App\Domain\Events\EventsServiceProvider;
use App\Domain\People\PeopleServiceProvider;
use Illuminate\Support\ServiceProvider;

final class ContactsServiceProvider extends ServiceProvider
{
    public const string CLASSIFICATIONS = 'contacts.classifications';

    public function register(): void
    {
        // Pravidla se vylučují, pořadí na výsledek nemá vliv.
        $this->app->tag([PrivateContact::class, WorkContact::class, UnknownContact::class], self::CLASSIFICATIONS);
        ContactClassifier::bind($this->app, self::CLASSIFICATIONS);
        $this->app->tag([ContactsChanged::class], EventsServiceProvider::TYPES);
        $this->app->tag([ContactsMergeStep::class], PeopleServiceProvider::MERGE_STEPS);
        $this->app->tag([ContactsErasureStep::class], PeopleServiceProvider::ERASURE_STEPS);
    }
}
