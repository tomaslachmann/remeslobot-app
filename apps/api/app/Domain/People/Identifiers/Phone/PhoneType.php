<?php

namespace App\Domain\People\Identifiers\Phone;

use App\Domain\People\Identifiers\IdentifierType;
use App\Domain\People\Identifiers\InvalidIdentifier;
use libphonenumber\NumberParseException;
use libphonenumber\PhoneNumberFormat;
use libphonenumber\PhoneNumberUtil;

/**
 * Telefonní číslo v E.164 (`+420777123456`). Číslo bez předvolby se bere jako české:
 * pilot jede pro české firmy (vize v4). Číslo, které podle plánu číslování neexistuje,
 * je neplatné, ať se nikdo nespáruje podle překlepu.
 */
final class PhoneType implements IdentifierType
{
    private const string DEFAULT_REGION = 'CZ';

    public function name(): string
    {
        return 'phone';
    }

    public function normalize(string $value): string
    {
        $numbers = PhoneNumberUtil::getInstance();

        try {
            $number = $numbers->parse($value, self::DEFAULT_REGION);
        } catch (NumberParseException) {
            throw InvalidIdentifier::of($this->name());
        }

        if (! $numbers->isValidNumber($number)) {
            throw InvalidIdentifier::of($this->name());
        }

        return $numbers->format($number, PhoneNumberFormat::E164);
    }
}
