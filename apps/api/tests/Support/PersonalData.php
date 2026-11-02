<?php

namespace Tests\Support;

use App\Domain\People\Identifiers\InvalidIdentifier;
use App\Domain\People\Identifiers\Phone\PhoneType;
use Illuminate\Support\Str;
use libphonenumber\PhoneNumberFormat;
use libphonenumber\PhoneNumberUtil;

/**
 * Hledá osobní údaje v událostech, logu a payloadu (ADR 0040) tak, aby výsledek nezávisel na náhodných ID.
 *
 * Údaj se hledá jen celý: hodnota (i klíč) payloadu se mu rovná, nebo ho obsahuje jako samostatný
 * úsek, ne uprostřed delšího slova či čísla. Krátký podřetězec (`731`) se nehledá nikdy. Telefon
 * se hledá v E.164, mezinárodním i národním tvaru, velikost písmen se nerozlišuje (e-mail, jméno).
 * UUID se přeskakuje: nese jen ID a jeho hex skupiny by náhodou mohly tvořit číslo.
 */
final class PersonalData
{
    /**
     * Tvary údajů z `$values`, které se v `$payload` (rekurzivně) objevily.
     *
     * @param  list<string>  $values
     * @return list<string>
     */
    public static function found(mixed $payload, array $values): array
    {
        $forms = array_unique(array_filter(array_merge(...array_map(self::forms(...), $values)), fn (string $form) => $form !== ''));
        $texts = self::texts($payload);

        return array_values(array_filter($forms, fn (string $form) => array_any($texts, fn (string $text) => self::contains($text, $form))));
    }

    /**
     * @return list<string>
     */
    private static function forms(string $value): array
    {
        $value = trim($value);

        try {
            $e164 = (new PhoneType)->normalize($value);
        } catch (InvalidIdentifier) {
            return [$value];
        }

        $numbers = PhoneNumberUtil::getInstance();
        $number = $numbers->parse($e164);

        return [
            $value,
            $e164,
            $numbers->format($number, PhoneNumberFormat::INTERNATIONAL),
            $numbers->format($number, PhoneNumberFormat::NATIONAL),
            $numbers->getNationalSignificantNumber($number),
        ];
    }

    /**
     * Všechny skalární hodnoty a klíče payloadu jako text, bez UUID.
     *
     * @return list<string>
     */
    private static function texts(mixed $payload): array
    {
        if (is_object($payload)) {
            $payload = get_object_vars($payload);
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

        $text = (string) $payload;

        return Str::isUuid($text) ? [] : [$text];
    }

    private static function contains(string $text, string $form): bool
    {
        return preg_match('/(?<![\p{L}\p{N}])'.preg_quote($form, '/').'(?![\p{L}\p{N}])/iu', $text) === 1;
    }
}
