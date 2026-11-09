<?php

namespace App\Domain\People\UnverifiedContacts\PremiumRate;

use App\Domain\People\Identifiers\Identifier;
use App\Domain\People\Identifiers\InvalidIdentifier;
use libphonenumber\PhoneNumberType;
use libphonenumber\PhoneNumberUtil;

/**
 * Placená linka jako neověřený kontakt neprojde (rozhodnutí manažera k review #820): řemeslník na
 * kontakt ťukne a volá, cizí člověk by ho tak jedním ťuknutím poslal na drahé číslo. Platí jen pro
 * kontakt, který o sobě uvedl zákazník; identifikátory se tím neřídí, proto to není v `PhoneType`.
 */
final class PremiumRateNumbers
{
    private const string PHONE = 'phone';

    /**
     * Vrátí identifikátor beze změny, placenou linku odmítne jako neplatnou.
     *
     * @throws InvalidIdentifier
     */
    public static function refuse(Identifier $identifier): Identifier
    {
        if ($identifier->type !== self::PHONE) {
            return $identifier;
        }
        $numbers = PhoneNumberUtil::getInstance();

        return $numbers->getNumberType($numbers->parse($identifier->value)) === PhoneNumberType::PREMIUM_RATE
            ? throw InvalidIdentifier::of($identifier->type)
            : $identifier;
    }
}
