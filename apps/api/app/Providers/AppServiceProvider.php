<?php

namespace App\Providers;

use App\Http\OpenApi\Units\UnitSchema;
use App\Http\RateLimits;
use App\Support\Database\Wipe\WipeWithFunctionsCommand;
use App\Support\Queue\RunWorkerCommand;
use App\Support\Tenancy\Connections;
use App\Support\Time\DatabaseHolidayCalendar;
use App\Support\Time\HolidayCalendar;
use Dedoc\Scramble\Scramble;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Connectors\ConnectionFactory;
use Illuminate\Database\Console\WipeCommand;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Scoped: načtené svátky se zahodí po každém požadavku i jobu (DatabaseHolidayCalendar).
        // Alias: kontrola pokrytí (`holidays:check-coverage`) dostane stejnou instanci jako aplikace.
        $this->app->scoped(DatabaseHolidayCalendar::class);
        $this->app->alias(DatabaseHolidayCalendar::class, HolidayCalendar::class);

        // `db:wipe` (i v `migrate:fresh`) maže i funkce aplikace (#377). `extend`, ne `bind`:
        // vestavěné příkazy registruje odložený provider Laravelu až po tomto a vazbu by přepsal.
        $this->app->extend(WipeCommand::class, fn () => $this->app->make(WipeWithFunctionsCommand::class));
    }

    public function boot(): void
    {
        Connections::register($this->app->make(DatabaseManager::class), $this->app->make(ConnectionFactory::class));
        RateLimits::register();
        Scramble::configure()->withDocumentTransformers(UnitSchema::class);

        if ($this->app->runningInConsole()) {
            $this->commands([RunWorkerCommand::class]);
        }

        // Každý naplánovaný příkaz běží za minutu jednou, i se dvěma replikami scheduleru (#118);
        // zámek drží databázová cache (`cache.schedule_store`). Naplánovaná closure potřebuje
        // `name()`, jinak ji Laravel vynechá (test to hlídá).
        Schedule::alwaysOnOneServer();
    }
}
