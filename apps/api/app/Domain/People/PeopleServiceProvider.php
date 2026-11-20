<?php

namespace App\Domain\People;

use App\Domain\Events\EventsServiceProvider;
use App\Domain\People\Events\PersonContactRefusalChanged;
use App\Domain\People\Events\PersonCreated;
use App\Domain\People\Events\PersonIdentifierAdded;
use App\Domain\People\Events\PersonNamed;
use App\Domain\People\Events\PersonNameFormsRecorded;
use App\Domain\People\Events\PersonReplyModeChanged;
use App\Domain\People\Events\PersonRoleAdded;
use App\Domain\People\Events\PersonUnverifiedContactRecorded;
use App\Domain\People\Identifiers\Email\EmailType;
use App\Domain\People\Identifiers\IdentifierType;
use App\Domain\People\Identifiers\IdentifierTypes;
use App\Domain\People\Identifiers\Phone\PhoneType;
use App\Domain\People\Names\PersonNamedTrigger;
use Illuminate\Support\ServiceProvider;

/**
 * Modul lidí: druhy identifikátorů, typy událostí a konzument, který doplní tvary jména.
 */
final class PeopleServiceProvider extends ServiceProvider
{
    /** Druhy identifikátorů ({@see IdentifierType}) se registrují pod tímto tagem. */
    public const string IDENTIFIER_TYPES = 'people.identifier_types';

    public function register(): void
    {
        $this->app->tag([PhoneType::class, EmailType::class], self::IDENTIFIER_TYPES);

        IdentifierTypes::bind($this->app, self::IDENTIFIER_TYPES);

        $this->app->tag([PersonCreated::class, PersonRoleAdded::class, PersonIdentifierAdded::class, PersonNamed::class, PersonNameFormsRecorded::class, PersonUnverifiedContactRecorded::class, PersonReplyModeChanged::class, PersonContactRefusalChanged::class], EventsServiceProvider::TYPES);
        $this->app->tag([PersonNamedTrigger::class], EventsServiceProvider::CONSUMERS);
    }
}
