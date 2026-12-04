<?php

namespace App\Domain\People\Identifiers\Phone;

use App\Domain\People\Identifiers\AcceptsUnverified;
use App\Domain\People\Identifiers\IdentifierType;
use App\Domain\People\Identifiers\InvalidIdentifier;
use libphonenumber\NumberParseException;
use libphonenumber\PhoneNumberFormat;
use libphonenumber\PhoneNumberType;
use libphonenumber\PhoneNumberUtil;

/**
 * Telefonní číslo v E.164 (`+420777123456`). Číslo bez předvolby používá region firmy.
 * Produkční poskytovatel regionu vyžaduje aktivní kontext firmy. Číslo, které podle plánu
 * číslování neexistuje, je neplatné, aby se nikdo nespároval podle překlepu.
 */
final class PhoneType implements AcceptsUnverified, IdentifierType
{
    public const string NAME = 'phone';

    /**
     * Tvar telefonního čísla: volitelně `tel:`, pak jen `+`, číslice, mezery a oddělovače
     * `().-/`. Nezlomitelné a jiné vodorovné mezery (U+00A0 z kopírování z webu) se před
     * kontrolou převedou na obyčejnou mezeru. Text kolem čísla, písmena ani linka (`ext. 12`) neprojdou:
     * knihovna by je jinak tiše zahodila a spárovala číslo vytažené z věty.
     */
    private const string SHAPE = '~^(?:tel:)?([0-9\s().\-/+]+)$~i';

    public function __construct(private readonly PhoneRegion $region) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function normalize(string $value): string
    {
        $spaced = trim((string) preg_replace('/\h+/u', ' ', $value));

        if (preg_match(self::SHAPE, $spaced, $shape) !== 1) {
            throw InvalidIdentifier::of($this->name());
        }

        $numbers = PhoneNumberUtil::getInstance();

        try {
            $number = $numbers->parse($shape[1], $this->region->current());
        } catch (NumberParseException) {
            throw InvalidIdentifier::of($this->name());
        }

        if (! $numbers->isValidNumber($number)) {
            throw InvalidIdentifier::of($this->name());
        }

        return $numbers->format($number, PhoneNumberFormat::E164);
    }

    /**
     * Placená linka jako neověřený kontakt neprojde (rozhodnutí manažera k review #820): řemeslník na
     * kontakt ťukne a volá, cizí člověk by ho tak jedním ťuknutím poslal na drahé číslo.
     */
    public function acceptsUnverified(string $normalized): bool
    {
        $numbers = PhoneNumberUtil::getInstance();

        return $numbers->getNumberType($numbers->parse($normalized)) !== PhoneNumberType::PREMIUM_RATE;
    }

    /**
     * Jde na číslo poslat SMS podle typu čísla (`libphonenumber`): mobil, nebo „pevná linka nebo mobil“; pevná ani
     * prémiová linka ne. Jediná definice pro SMS s kódem přihlášení i odpověď zákazníkovi (#1037).
     */
    public function textable(string $normalized): bool
    {
        $numbers = PhoneNumberUtil::getInstance();

        return in_array($numbers->getNumberType($numbers->parse($normalized)), [PhoneNumberType::MOBILE, PhoneNumberType::FIXED_LINE_OR_MOBILE], true);
    }

    /** Mezinárodní zápis s mezerami, jako v návrhu („+420 777 123 456“). */
    public function shown(string $normalized): string
    {
        $numbers = PhoneNumberUtil::getInstance();

        return $numbers->format($numbers->parse($normalized), PhoneNumberFormat::INTERNATIONAL);
    }
}
