<?php

namespace App\Domain\People;

use App\Domain\Events\EventsServiceProvider;
use App\Domain\People\Events\PersonCreated;
use App\Domain\People\Events\PersonIdentifierAdded;
use App\Domain\People\Events\PersonRoleAdded;
use App\Domain\People\Identifiers\Email\EmailType;
use App\Domain\People\Identifiers\IdentifierType;
use App\Domain\People\Identifiers\IdentifierTypes;
use App\Domain\People\Identifiers\Phone\PhoneType;
use Illuminate\Support\ServiceProvider;

/**
 * Modul lidí: druhy identifikátorů a typy událostí.
 */
final class PeopleServiceProvider extends ServiceProvider
{
    /** Druhy identifikátorů ({@see IdentifierType}) se registrují pod tímto tagem. */
    public const string IDENTIFIER_TYPES = 'people.identifier_types';

    public function register(): void
    {
        $this->app->tag([PhoneType::class, EmailType::class], self::IDENTIFIER_TYPES);

        IdentifierTypes::bind($this->app, self::IDENTIFIER_TYPES);

        $this->app->tag([PersonCreated::class, PersonRoleAdded::class, PersonIdentifierAdded::class], EventsServiceProvider::TYPES);
    }
}
