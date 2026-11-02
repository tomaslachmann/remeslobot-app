<?php

namespace App\Domain\Company;

use App\Domain\Company\Events\CompanyCreated;
use App\Domain\Company\Events\CompanyRenamed;
use App\Domain\Company\Events\MemberAccepted;
use App\Domain\Company\Events\MemberAdded;
use App\Domain\Company\Events\PhoneRegionChanged;
use App\Domain\Company\Phone\CompanyPhoneRegion;
use App\Domain\Events\EventsServiceProvider;
use App\Domain\People\Identifiers\Phone\PhoneRegion;
use Illuminate\Support\ServiceProvider;

/**
 * Modul firmy: registruje své typy událostí.
 */
final class CompanyServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(PhoneRegion::class, CompanyPhoneRegion::class);

        $this->app->tag([CompanyCreated::class, CompanyRenamed::class, MemberAdded::class, MemberAccepted::class, PhoneRegionChanged::class], EventsServiceProvider::TYPES);
    }
}
