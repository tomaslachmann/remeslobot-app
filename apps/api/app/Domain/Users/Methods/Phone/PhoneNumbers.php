<?php

namespace App\Domain\Users\Methods\Phone;

use App\Domain\People\Identifiers\InvalidIdentifier;
use App\Domain\People\Identifiers\Phone\PhoneType;
use App\Domain\Users\SignIn\SignInRejected;
use App\Domain\Users\SignInSettings;
use libphonenumber\PhoneNumberUtil;

/** Telefon pro přihlášení v E.164 stejnou normalizací jako identifikátory lidí. */
final class PhoneNumbers
{
    /** @throws SignInRejected neplatné číslo */
    public static function normalize(string $phone): string
    {
        try {
            return self::type()->normalize($phone);
        } catch (InvalidIdentifier) {
            throw SignInRejected::invalidPhone();
        }
    }

    /**
     * Kód z SMS jde poslat jen na číslo, na které jde SMS ({@see PhoneType::textable()}), z povolených regionů (`sign_in.sms_regions`).
     *
     * @param  string  $phone  číslo v E.164
     *
     * @throws SignInRejected číslo, na které kód neposíláme
     */
    public static function assertTextable(string $phone): void
    {
        $numbers = PhoneNumberUtil::getInstance();
        $number = $numbers->parse($phone);
        if (! in_array($numbers->getRegionCodeForNumber($number), SignInSettings::smsRegions(), true)
            || ! self::type()->textable($phone)) {
            throw SignInRejected::unsupportedPhone();
        }
    }

    private static function type(): PhoneType
    {
        return new PhoneType(new DefaultPhoneRegion);
    }
}
