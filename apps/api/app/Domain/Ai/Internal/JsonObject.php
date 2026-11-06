<?php

namespace App\Domain\Ai\Internal;

use InvalidArgumentException;
use JsonException;
use stdClass;

/**
 * JSON objekt bez asociativních polí: prázdný objekt `{}` zůstane objektem, ne prázdným polem.
 * Pro všechno, co jde poskytovateli nebo do záznamu tak, jak to přišlo (bloky odpovědi, vstup
 * nástroje, schéma).
 */
final class JsonObject
{
    /** Jak se kóduje všechno, co jde poskytovateli a do záznamu: čeština a lomítka beze změny. */
    public const int FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR;

    /**
     * @param  string  $what  co se dekóduje, pro chybovou zprávu
     *
     * @throws InvalidArgumentException když to není platný JSON objekt
     */
    public static function decode(string $json, string $what): stdClass
    {
        $value = self::parse($json, $what);

        return $value instanceof stdClass ? $value : throw self::notObject($what);
    }

    /**
     * @param-out string $canonical
     *
     * @return array<string, mixed>
     */
    public static function decodeAssociative(string $json, string $what, ?string &$canonical): array
    {
        try {
            $object = self::decode($json, $what);
        } catch (InvalidArgumentException $e) {
            // PHP neumí klíč začínající NUL ve stdClass. V poli ho volající může odmítnout.
            if ($e->getPrevious()?->getCode() !== JSON_ERROR_INVALID_PROPERTY_NAME) {
                throw $e;
            }

            $value = self::parse($json, $what, associative: true);
            if (! is_array($value) || ! str_starts_with(ltrim($json), '{')) {
                throw self::notObject($what);
            }
            $canonical = $json;

            /** @var array<string, mixed> $value */
            return $value;
        }

        $canonical = self::encode($object);

        /** @var array<string, mixed> $value */
        $value = self::arrays($object);

        return $value;
    }

    private static function parse(string $json, string $what, bool $associative = false): mixed
    {
        try {
            return json_decode($json, $associative, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new InvalidArgumentException("{$what} není platný JSON.", previous: $e);
        }
    }

    private static function notObject(string $what): InvalidArgumentException
    {
        return new InvalidArgumentException("{$what} musí být JSON objekt.");
    }

    private static function arrays(mixed $value): mixed
    {
        if ($value instanceof stdClass) {
            $value = (array) $value;
        }

        return is_array($value) ? array_map(self::arrays(...), $value) : $value;
    }

    /**
     * Hodnota jako JSON; objekty (`stdClass`) zůstanou objekty, i prázdné.
     */
    public static function encode(mixed $value): string
    {
        return json_encode($value, self::FLAGS);
    }

    /**
     * Neprázdný platný JSON: vstup, který model stihl celý dopsat.
     */
    public static function isComplete(string $json): bool
    {
        return trim($json) !== '' && json_validate($json);
    }
}
