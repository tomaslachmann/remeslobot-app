<?php

use App\Domain\Actions\ActionsServiceProvider;
use App\Domain\Ai\AiServiceProvider;
use App\Domain\Calendar\CalendarServiceProvider;
use App\Domain\Company\CompanyServiceProvider;
use App\Domain\Events\EventsServiceProvider;
use App\Domain\People\PeopleServiceProvider;
use App\Domain\Rooms\RoomsServiceProvider;
use App\Providers\AppServiceProvider;

return [
    AppServiceProvider::class,
    ActionsServiceProvider::class,
    AiServiceProvider::class,
    EventsServiceProvider::class,
    CompanyServiceProvider::class,
    CalendarServiceProvider::class,
    PeopleServiceProvider::class,
    RoomsServiceProvider::class,
];
