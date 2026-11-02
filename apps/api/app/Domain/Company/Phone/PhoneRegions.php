<?php

namespace App\Domain\Company\Phone;

use libphonenumber\PhoneNumberUtil;

/** Regiony, pro které knihovna umí vykládat národní zápis. */
final class PhoneRegions
{
    public static function supports(string $region): bool
    {
        return in_array($region, PhoneNumberUtil::getInstance()->getSupportedRegions(), true);
    }
}
