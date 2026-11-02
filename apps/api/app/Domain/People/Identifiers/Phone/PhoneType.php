<?php

namespace App\Domain\People\Identifiers\Phone;

use App\Domain\Company\Company;
use App\Domain\People\Identifiers\IdentifierType;
use App\Domain\People\Identifiers\InvalidIdentifier;
use App\Support\Tenancy\CompanyContext;
use libphonenumber\NumberParseException;
use libphonenumber\PhoneNumberFormat;
use libphonenumber\PhoneNumberUtil;

/**
 * Telefonní číslo v E.164 (`+420777123456`). Číslo bez předvolby používá region firmy.
 * Číslo, které podle plánu číslování neexistuje,
 * je neplatné, ať se nikdo nespáruje podle překlepu.
 */
final class PhoneType implements IdentifierType
{
    private const string DEFAULT_REGION = 'CZ';

    /**
     * Tvar telefonního čísla: volitelně `tel:`, pak jen `+`, číslice, mezery a oddělovače
     * `().-/`. Nezlomitelné a jiné vodorovné mezery (U+00A0 z kopírování z webu) se před
     * kontrolou převedou na obyčejnou mezeru. Text kolem čísla, písmena ani linka (`ext. 12`) neprojdou:
     * knihovna by je jinak tiše zahodila a spárovala číslo vytažené z věty.
     */
    private const string SHAPE = '~^(?:tel:)?([0-9\s().\-/+]+)$~i';

    public function name(): string
    {
        return 'phone';
    }

    public function normalize(string $value): string
    {
        $spaced = trim((string) preg_replace('/\h+/u', ' ', $value));

        if (preg_match(self::SHAPE, $spaced, $shape) !== 1) {
            throw InvalidIdentifier::of($this->name());
        }

        $numbers = PhoneNumberUtil::getInstance();

        try {
            $region = CompanyContext::current() === null
                ? self::DEFAULT_REGION
                : Company::query()->findOrFail(CompanyContext::active())->phone_region;
            $number = $numbers->parse($shape[1], $region);
        } catch (NumberParseException) {
            throw InvalidIdentifier::of($this->name());
        }

        if (! $numbers->isValidNumber($number)) {
            throw InvalidIdentifier::of($this->name());
        }

        return $numbers->format($number, PhoneNumberFormat::E164);
    }
}
