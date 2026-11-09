<?php

namespace App\Domain\Company;

use App\Domain\Actions\ActiveMembers;
use App\Domain\Company\Events\CompanyCreated;
use App\Domain\Company\Events\CompanyDetailsConfirmed;
use App\Domain\Company\Events\CompanyRenamed;
use App\Domain\Company\Events\HomeBaseChanged;
use App\Domain\Company\Events\MemberAccepted;
use App\Domain\Company\Events\MemberAdded;
use App\Domain\Company\Events\PhoneRegionChanged;
use App\Domain\Company\Events\TradeAndRegionChanged;
use App\Domain\Company\Members\CompanyActiveMembers;
use App\Domain\Company\Persona\AssistantPersonas;
use App\Domain\Company\Persona\CompanyAssistantPersonas;
use App\Domain\Company\Phone\CompanyPhoneRegion;
use App\Domain\Events\EventsServiceProvider;
use App\Domain\People\Identifiers\Phone\PhoneRegion;
use Illuminate\Support\ServiceProvider;

/**
 * Modul firmy: registruje své typy událostí, region telefonních čísel firmy a personu parťáka
 * (do #75 z `companies`).
 */
final class CompanyServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(PhoneRegion::class, CompanyPhoneRegion::class);
        $this->app->bind(AssistantPersonas::class, CompanyAssistantPersonas::class);
        $this->app->bind(ActiveMembers::class, CompanyActiveMembers::class);

        $this->app->tag([CompanyCreated::class, CompanyRenamed::class, MemberAdded::class, MemberAccepted::class, PhoneRegionChanged::class, CompanyDetailsConfirmed::class, TradeAndRegionChanged::class, HomeBaseChanged::class], EventsServiceProvider::TYPES);
    }
}
