<?php

namespace Tests\Support;

use App\Domain\Company\Company;
use App\Domain\People\Identifiers\InvalidIdentifier;
use App\Domain\People\Identifiers\Phone\PhoneType;
use Illuminate\Contracts\Support\Arrayable;
use InvalidArgumentException;
use JsonSerializable;
use libphonenumber\PhoneNumberUtil;
use stdClass;
use Tests\Support\People\FixedPhoneRegion;

/**
 * Hledá osobní údaje v událostech, logu a payloadu (ADR 0040) tak, aby výsledek nezávisel na náhodných ID.
 *
 * Údaj se hledá jen celý, jako samostatný úsek textu, ne uprostřed delšího slova či čísla; krátký
 * podřetězec (`731`) se nehledá nikdy. Velikost písmen se nerozlišuje.
 *
 * - Národní čísla se vyhodnocují v předaném regionu (výchozí CZ); pro cizí region předej region nebo E.164.
 * - Telefon se porovnává bez oddělovačů (mezery, `-`, `.`, `/`, závorky), s předvolbou (`+420`,
 *   `00420`, `420`) i bez ní, takže projde každý zápis téhož čísla.
 * - Jméno z několika slov (jen písmena) se hledá celé i po slovech: samotné příjmení je taky údaj.
 *   Jiné pády se nehledají, bez parseru češtiny to nejde.
 * - Payload se prochází rekurzivně (hodnoty i klíče): pole, kolekce a modely (`Arrayable`),
 *   `JsonSerializable`, `stdClass` i JSON uložený v řetězci. Jiný objekt je chyba testu, aby nic
 *   neprošlo potichu. Text se prohledá i po URL dekódování (`%40`).
 * - UUID se z textu před hledáním vyjmou: nesou jen ID a jejich hex skupiny by náhodou mohly tvořit číslo.
 */
final class PersonalData
{
    /** Oddělovače, které se v zápisu telefonu mezi číslicemi ignorují. */
    private const string PHONE_SEPARATORS = '[\h.\-\/()]*';

    private const string UUID = '/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/i';

    /**
     * Údaje z `$values` (u jména i jeho slova), které se v `$payload` objevily.
     *
     * @param  list<string>  $values
     * @return list<string>
     */
    public static function found(mixed $payload, array $values, string $phoneRegion = Company::DEFAULT_PHONE_REGION): array
    {
        $texts = self::texts($payload);
        $needles = array_merge(...array_map(fn (string $value) => self::needles($value, $phoneRegion), $values));
        $found = array_filter($needles, fn (array $needle) => array_any($texts, fn (string $text) => preg_match($needle[1], $text) === 1));

        return array_values(array_unique(array_column($found, 0)));
    }

    /**
     * Regulární výrazy, kterými se údaj hledá, s tím, co se ve výsledku ohlásí.
     *
     * @return list<array{string, string}>
     */
    private static function needles(string $value, string $phoneRegion): array
    {
        $value = trim($value);

        if ($value === '') {
            return [];
        }

        try {
            $e164 = (new PhoneType(new FixedPhoneRegion($phoneRegion)))->normalize($value);
        } catch (InvalidIdentifier) {
            $words = preg_split('/\h+/u', $value) ?: [];
            $name = count($words) > 1 && preg_match('/^\p{L}+(?:[\h\'-]\p{L}+)*$/u', $value) === 1 ? $words : [];

            return array_map(fn (string $part) => [$part, self::segment(preg_quote($part, '/'))], [$value, ...$name]);
        }

        $numbers = PhoneNumberUtil::getInstance();
        $number = $numbers->parse($e164);
        $prefix = '(?:(?:\+|00)?'.self::digits((string) $number->getCountryCode()).self::PHONE_SEPARATORS.')?';

        return [[$e164, self::segment($prefix.self::digits($numbers->getNationalSignificantNumber($number)))]];
    }

    private static function digits(string $digits): string
    {
        return implode(self::PHONE_SEPARATORS, str_split($digits));
    }

    private static function segment(string $pattern): string
    {
        return '/(?<![\p{L}\p{N}])'.$pattern.'(?![\p{L}\p{N}])/iu';
    }

    /**
     * Všechny skalární hodnoty a klíče payloadu jako text, bez UUID.
     *
     * @return list<string>
     */
    private static function texts(mixed $payload): array
    {
        if (is_object($payload)) {
            return self::texts(match (true) {
                $payload instanceof Arrayable => $payload->toArray(),
                $payload instanceof JsonSerializable => $payload->jsonSerialize(),
                $payload instanceof stdClass => get_object_vars($payload),
                default => throw new InvalidArgumentException('Osobní údaje v '.$payload::class.' hledat neumím; předej pole, Arrayable nebo JsonSerializable.'),
            });
        }

        if (is_string($payload) && is_array($json = json_decode($payload, true))) {
            $payload = $json;
        }

        if (is_array($payload)) {
            $texts = [];

            foreach ($payload as $key => $value) {
                $texts = [...$texts, ...self::texts($key), ...self::texts($value)];
            }

            return $texts;
        }

        if (! is_string($payload) && ! is_int($payload) && ! is_float($payload)) {
            return [];
        }

        $text = (string) preg_replace(self::UUID, ' ', (string) $payload);

        return array_values(array_unique([$text, rawurldecode($text)]));
    }
}
