<?php

namespace App\Domain\Users\Methods\Phone;

use App\Domain\People\Identifiers\InvalidIdentifier;
use App\Domain\People\Identifiers\Phone\PhoneType;
use App\Domain\Users\SignIn\SignInRejected;

/** Telefon pro přihlášení v E.164 stejnou normalizací jako identifikátory lidí. */
final class PhoneNumbers
{
    /** @throws SignInRejected neplatné číslo */
    public static function normalize(string $phone): string
    {
        try {
            return (new PhoneType(new DefaultPhoneRegion))->normalize($phone);
        } catch (InvalidIdentifier) {
            throw SignInRejected::invalidPhone();
        }
    }
}
