<?php

namespace App\Domain\Company\Numbers;

use App\Domain\Company\Company;
use App\Domain\People\Identifiers\InvalidIdentifier;
use App\Domain\People\Identifiers\Phone\PhoneRegion;
use App\Domain\People\Identifiers\Phone\PhoneType;

/**
 * Mezinárodní číslo do E.164 stejnou normalizací jako identifikátory lidí ({@see PhoneType}).
 * Přijme E.164 i tvar MSISDN, jak čísla posílají operátoři (Vonage: `420…` bez `+`): mezinárodní
 * číslo bez `+` dostane `+` a dál ho ověří libphonenumber. Jedno místo pro příchozí SMS (#241),
 * doručenky (#1034) i hovory (#255).
 */
final class InternationalNumber
{
    /** Číslo v E.164, nebo `null`, když podle plánu číslování neexistuje. */
    public static function e164(string $number): ?string
    {
        $international = str_starts_with(ltrim($number), '+') ? $number : '+'.ltrim($number);
        $region = new class implements PhoneRegion
        {
            public function current(): string
            {
                return Company::DEFAULT_PHONE_REGION;
            }
        };
        try {
            return (new PhoneType($region))->normalize($international);
        } catch (InvalidIdentifier) {
            return null;
        }
    }
}
