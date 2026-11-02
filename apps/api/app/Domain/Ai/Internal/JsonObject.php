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
        try {
            $value = json_decode($json, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new InvalidArgumentException("{$what} není platný JSON.", previous: $e);
        }

        return $value instanceof stdClass ? $value : throw new InvalidArgumentException("{$what} musí být JSON objekt.");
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
