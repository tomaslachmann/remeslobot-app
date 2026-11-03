<?php

namespace App\Domain\Company\Phone;

use App\Domain\Actions\Rejection;
use libphonenumber\PhoneNumberUtil;

/** Regiony, pro které knihovna umí vykládat národní zápis. */
final class PhoneRegions
{
    public static function supports(string $region): bool
    {
        return in_array($region, PhoneNumberUtil::getInstance()->getSupportedRegions(), true);
    }

    /** @throws Rejection nepodporovaný region (`invalid_phone_region`) */
    public static function assertSupported(string $region): void
    {
        if (! self::supports($region)) {
            throw new Rejection('invalid_phone_region', 'Neplatný telefonní region; použijte podporovaný kód velkými písmeny.');
        }
    }
}
