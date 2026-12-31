<?php

use App\Domain\AccessGrants\AccessGrantsServiceProvider;
use App\Domain\Actions\ActionsServiceProvider;
use App\Domain\Ai\AiServiceProvider;
use App\Domain\Appointments\AppointmentsServiceProvider;
use App\Domain\Assistant\AssistantServiceProvider;
use App\Domain\Assistant\Gate\GateServiceProvider;
use App\Domain\Assistant\Modes\Watcher\TemplateOffersServiceProvider;
use App\Domain\Assistant\Modes\Watcher\WatcherServiceProvider;
use App\Domain\Assistant\PersonErasure\AssistantErasureServiceProvider;
use App\Domain\Assistant\Tools\ProposeRule\Learning\EvidenceServiceProvider;
use App\Domain\Assistant\Tools\TurnToolOperationsServiceProvider;
use App\Domain\Assistant\Tools\TurnToolRegistriesServiceProvider;
use App\Domain\Assistant\Tools\TurnToolsServiceProvider;
use App\Domain\BusinessRegister\BusinessRegisterServiceProvider;
use App\Domain\Calendar\CalendarServiceProvider;
use App\Domain\Company\CompanyServiceProvider;
use App\Domain\Contacts\ContactsServiceProvider;
use App\Domain\Conversation\ConversationServiceProvider;
use App\Domain\Costs\CostsServiceProvider;
use App\Domain\Crystallization\CrystallizationServiceProvider;
use App\Domain\CustomerPortal\CustomerPortalServiceProvider;
use App\Domain\Documents\DocumentsServiceProvider;
use App\Domain\Drawer\DrawerServiceProvider;
use App\Domain\Email\EmailServiceProvider;
use App\Domain\Evals\EvalsServiceProvider;
use App\Domain\Events\EventsServiceProvider;
use App\Domain\Exports\ExportsServiceProvider;
use App\Domain\Files\FilesServiceProvider;
use App\Domain\Files\PersonErasure\FilesErasureServiceProvider;
use App\Domain\Geocoding\GeocodingServiceProvider;
use App\Domain\HandoverProtocols\HandoverProtocolsServiceProvider;
use App\Domain\Jobs\JobsServiceProvider;
use App\Domain\Memories\MemoriesServiceProvider;
use App\Domain\Notebook\NotebookServiceProvider;
use App\Domain\Papers\PapersServiceProvider;
use App\Domain\People\PeopleServiceProvider;
use App\Domain\PriceList\PriceListServiceProvider;
use App\Domain\Proposals\ProposalsServiceProvider;
use App\Domain\Push\PushServiceProvider;
use App\Domain\Quarantine\QuarantineServiceProvider;
use App\Domain\Quotes\QuotesServiceProvider;
use App\Domain\Rooms\RoomsServiceProvider;
use App\Domain\Routing\RoutingServiceProvider;
use App\Domain\Rules\RulesServiceProvider;
use App\Domain\Scheduling\SchedulingServiceProvider;
use App\Domain\Sms\SmsServiceProvider;
use App\Domain\SpendingCap\SpendingCapServiceProvider;
use App\Domain\Steps\StepsServiceProvider;
use App\Domain\Subscriptions\SubscriptionsServiceProvider;
use App\Domain\Users\UsersServiceProvider;
use App\Providers\AppServiceProvider;

return [
    AppServiceProvider::class,
    ActionsServiceProvider::class,
    AiServiceProvider::class,
    EventsServiceProvider::class,
    FilesServiceProvider::class,
    BusinessRegisterServiceProvider::class,
    GeocodingServiceProvider::class,
    HandoverProtocolsServiceProvider::class,
    RoutingServiceProvider::class,
    CompanyServiceProvider::class,
    SubscriptionsServiceProvider::class,
    CalendarServiceProvider::class,
    PapersServiceProvider::class,
    PeopleServiceProvider::class,
    ContactsServiceProvider::class,
    AccessGrantsServiceProvider::class,
    PriceListServiceProvider::class,
    JobsServiceProvider::class,
    CustomerPortalServiceProvider::class,
    QuotesServiceProvider::class,
    DocumentsServiceProvider::class,
    ExportsServiceProvider::class,
    AppointmentsServiceProvider::class,
    DrawerServiceProvider::class,
    RoomsServiceProvider::class,
    StepsServiceProvider::class,
    ConversationServiceProvider::class,
    CostsServiceProvider::class,
    FilesErasureServiceProvider::class,
    ProposalsServiceProvider::class,
    RulesServiceProvider::class,
    SchedulingServiceProvider::class,
    MemoriesServiceProvider::class,
    NotebookServiceProvider::class,
    AssistantServiceProvider::class,
    GateServiceProvider::class,
    AssistantErasureServiceProvider::class,
    TurnToolsServiceProvider::class,
    TurnToolOperationsServiceProvider::class,
    TurnToolRegistriesServiceProvider::class,
    TemplateOffersServiceProvider::class,
    EvidenceServiceProvider::class,
    WatcherServiceProvider::class,
    SpendingCapServiceProvider::class,
    // Po asistentovi: chybu celé konfigurace modelu (ovladač, AI_EFFORT) nahlásí kontrola režimů.
    QuarantineServiceProvider::class,
    CrystallizationServiceProvider::class,
    SmsServiceProvider::class,
    EmailServiceProvider::class,
    PushServiceProvider::class,
    UsersServiceProvider::class,
    EvalsServiceProvider::class,
];
