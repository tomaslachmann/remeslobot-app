<?php

namespace App\Domain\Company;

use App\Domain\Company\Events\CompanyCreated;
use App\Domain\Company\Events\CompanyRenamed;
use App\Domain\Company\Events\MemberAccepted;
use App\Domain\Company\Events\MemberAdded;
use App\Domain\Company\Persona\AssistantPersonas;
use App\Domain\Company\Persona\CompanyAssistantPersonas;
use App\Domain\Events\EventsServiceProvider;
use Illuminate\Support\ServiceProvider;

/**
 * Modul firmy: registruje své typy událostí a personu parťáka (do #75 z `companies`).
 */
final class CompanyServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([CompanyCreated::class, CompanyRenamed::class, MemberAdded::class, MemberAccepted::class], EventsServiceProvider::TYPES);
        $this->app->bind(AssistantPersonas::class, CompanyAssistantPersonas::class);
    }
}
