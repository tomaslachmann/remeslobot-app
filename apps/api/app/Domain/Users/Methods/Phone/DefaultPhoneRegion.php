<?php

namespace App\Domain\Users\Methods\Phone;

use App\Domain\Company\Company;
use App\Domain\People\Identifiers\Phone\PhoneRegion;

/** Přihlášení ještě nemá firmu: číslo bez předvolby bere výchozí region firem. */
final class DefaultPhoneRegion implements PhoneRegion
{
    public function current(): string
    {
        return Company::DEFAULT_PHONE_REGION;
    }
}
