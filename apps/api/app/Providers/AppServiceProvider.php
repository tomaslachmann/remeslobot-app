<?php

namespace App\Providers;

use App\Support\Tenancy\Connections;
use Illuminate\Database\Connectors\ConnectionFactory;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Connections::register($this->app->make(DatabaseManager::class), $this->app->make(ConnectionFactory::class));
    }
}
