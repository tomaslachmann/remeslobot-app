<?php

namespace App\Domain\Users\Methods\Phone;

use App\Domain\People\Identifiers\InvalidIdentifier;
use App\Domain\People\Identifiers\Phone\PhoneType;
use App\Domain\Users\SignIn\SignInRejected;
use libphonenumber\PhoneNumberType;
use libphonenumber\PhoneNumberUtil;

/** Telefon pro přihlášení v E.164 stejnou normalizací jako identifikátory lidí. */
final class PhoneNumbers
{
    /** Typy čísel, na která jde poslat SMS s kódem (ne pevná linka, prémiová linka…). */
    private const array TEXTABLE = [PhoneNumberType::MOBILE, PhoneNumberType::FIXED_LINE_OR_MOBILE];

    /** @throws SignInRejected neplatné číslo */
    public static function normalize(string $phone): string
    {
        try {
            return (new PhoneType(new DefaultPhoneRegion))->normalize($phone);
        } catch (InvalidIdentifier) {
            throw SignInRejected::invalidPhone();
        }
    }

    /**
     * Kód z SMS jde poslat jen na mobilní číslo z povolených regionů (`sign_in.sms_regions`).
     *
     * @param  string  $phone  číslo v E.164
     *
     * @throws SignInRejected číslo, na které kód neposíláme
     */
    public static function assertTextable(string $phone): void
    {
        $numbers = PhoneNumberUtil::getInstance();
        $number = $numbers->parse($phone);
        /** @var list<string> $regions */
        $regions = config('sign_in.sms_regions', []);
        if (! in_array($numbers->getRegionCodeForNumber($number), $regions, true)
            || ! in_array($numbers->getNumberType($number), self::TEXTABLE, true)) {
            throw SignInRejected::unsupportedPhone();
        }
    }
}
