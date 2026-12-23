<?php

namespace App\Domain\People;

use App\Domain\Events\EventsServiceProvider;
use App\Domain\People\Erasure\ErasureStep;
use App\Domain\People\Erasure\ErasureSteps;
use App\Domain\People\Events\PersonBillingDetailsChanged;
use App\Domain\People\Events\PersonContactRefusalChanged;
use App\Domain\People\Events\PersonCreated;
use App\Domain\People\Events\PersonErased;
use App\Domain\People\Events\PersonIdentifierAdded;
use App\Domain\People\Events\PersonIdentifierComplained;
use App\Domain\People\Events\PersonIdentifierRemoved;
use App\Domain\People\Events\PersonNamed;
use App\Domain\People\Events\PersonNameFormsRecorded;
use App\Domain\People\Events\PersonReplyModeChanged;
use App\Domain\People\Events\PersonRoleAdded;
use App\Domain\People\Events\PersonRoleRemoved;
use App\Domain\People\Events\PersonsMerged;
use App\Domain\People\Events\PersonUnverifiedContactRecorded;
use App\Domain\People\Identifiers\Email\EmailType;
use App\Domain\People\Identifiers\IdentifierType;
use App\Domain\People\Identifiers\IdentifierTypes;
use App\Domain\People\Identifiers\Phone\PhoneType;
use App\Domain\People\Merge\MergeStep;
use App\Domain\People\Merge\MergeSteps;
use App\Domain\People\Merge\People\PeopleMergeStep;
use App\Domain\People\Names\PersonNamedTrigger;
use App\Domain\People\PersonErasure\PeopleErasureStep;
use Illuminate\Support\ServiceProvider;

/**
 * Modul lidí: druhy identifikátorů, kroky sloučení a výmazu, typy událostí a konzument, který doplní tvary jména.
 */
final class PeopleServiceProvider extends ServiceProvider
{
    /** Druhy identifikátorů ({@see IdentifierType}) se registrují pod tímto tagem. */
    public const string IDENTIFIER_TYPES = 'people.identifier_types';

    /** Kroky sloučení lidí ({@see MergeStep}): každá doména, která odkazuje na člověka, registruje svůj pod tímto tagem. */
    public const string MERGE_STEPS = 'people.merge_steps';

    /** Kroky výmazu člověka ({@see ErasureStep}): každá doména, která o člověku něco drží, registruje svůj pod tímto tagem. */
    public const string ERASURE_STEPS = 'people.erasure_steps';

    public function register(): void
    {
        $this->app->tag([PhoneType::class, EmailType::class], self::IDENTIFIER_TYPES);

        IdentifierTypes::bind($this->app, self::IDENTIFIER_TYPES);

        $this->app->tag([PeopleMergeStep::class], self::MERGE_STEPS);
        MergeSteps::bind($this->app, self::MERGE_STEPS);
        $this->app->tag([PeopleErasureStep::class], self::ERASURE_STEPS);
        ErasureSteps::bind($this->app, self::ERASURE_STEPS);

        $this->app->tag([PersonCreated::class, PersonRoleAdded::class, PersonRoleRemoved::class, PersonIdentifierAdded::class, PersonIdentifierRemoved::class, PersonIdentifierComplained::class, PersonNamed::class, PersonNameFormsRecorded::class, PersonUnverifiedContactRecorded::class, PersonReplyModeChanged::class, PersonContactRefusalChanged::class, PersonBillingDetailsChanged::class, PersonsMerged::class, PersonErased::class], EventsServiceProvider::TYPES);
        $this->app->tag([PersonNamedTrigger::class], EventsServiceProvider::CONSUMERS);
    }
}
