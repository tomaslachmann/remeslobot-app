<?php

namespace App\Domain\People;

use App\Domain\Assistant\AssistantServiceProvider;
use App\Domain\Assistant\Tools\ProposeBillingDetails\ProposeBillingDetailsTool;
use App\Domain\Assistant\Tools\SearchBusinessRegister\SearchBusinessRegisterTool;
use App\Domain\Events\EventsServiceProvider;
use App\Domain\People\Events\PersonBillingDetailsChanged;
use App\Domain\People\Events\PersonContactRefusalChanged;
use App\Domain\People\Events\PersonCreated;
use App\Domain\People\Events\PersonIdentifierAdded;
use App\Domain\People\Events\PersonNamed;
use App\Domain\People\Events\PersonNameFormsRecorded;
use App\Domain\People\Events\PersonReplyModeChanged;
use App\Domain\People\Events\PersonRoleAdded;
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
use App\Domain\Proposals\Commands\SetPersonBillingDetails\SetPersonBillingDetailsCommand;
use App\Domain\Proposals\ProposalsServiceProvider;
use Illuminate\Support\ServiceProvider;

/**
 * Modul lidí: druhy identifikátorů, kroky sloučení, typy událostí a konzument, který doplní tvary jména. Fakturační
 * údaje (#48) přidávají nástroje Báry (dohledání v registru firem, návrh zápisu) a příkaz karty zápisu.
 */
final class PeopleServiceProvider extends ServiceProvider
{
    /** Druhy identifikátorů ({@see IdentifierType}) se registrují pod tímto tagem. */
    public const string IDENTIFIER_TYPES = 'people.identifier_types';

    /** Kroky sloučení lidí ({@see MergeStep}): každá doména, která odkazuje na člověka, registruje svůj pod tímto tagem. */
    public const string MERGE_STEPS = 'people.merge_steps';

    public function register(): void
    {
        $this->app->tag([PhoneType::class, EmailType::class], self::IDENTIFIER_TYPES);

        IdentifierTypes::bind($this->app, self::IDENTIFIER_TYPES);

        $this->app->tag([PeopleMergeStep::class], self::MERGE_STEPS);
        MergeSteps::bind($this->app, self::MERGE_STEPS);

        $this->app->tag([PersonCreated::class, PersonRoleAdded::class, PersonIdentifierAdded::class, PersonNamed::class, PersonNameFormsRecorded::class, PersonUnverifiedContactRecorded::class, PersonReplyModeChanged::class, PersonContactRefusalChanged::class, PersonBillingDetailsChanged::class, PersonsMerged::class], EventsServiceProvider::TYPES);
        $this->app->tag([PersonNamedTrigger::class], EventsServiceProvider::CONSUMERS);

        $this->app->tag([SearchBusinessRegisterTool::class, ProposeBillingDetailsTool::class], AssistantServiceProvider::TOOLS);
        $this->app->tag([SetPersonBillingDetailsCommand::class], ProposalsServiceProvider::COMMANDS);
    }
}
