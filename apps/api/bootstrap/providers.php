<?php

use App\Domain\Actions\ActionsServiceProvider;
use App\Domain\Ai\AiServiceProvider;
use App\Providers\AppServiceProvider;

return [
    AppServiceProvider::class,
    ActionsServiceProvider::class,
    AiServiceProvider::class,
];
