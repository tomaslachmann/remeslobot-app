<?php

namespace App\Domain\Company\Phone;

use App\Domain\Company\Company;
use App\Domain\People\Identifiers\Phone\PhoneRegion;

final class CompanyPhoneRegion implements PhoneRegion
{
    public function current(): string
    {
        return Company::current()->phone_region;
    }
}
