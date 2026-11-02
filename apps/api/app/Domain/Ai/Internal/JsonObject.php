<?php

namespace App\Domain\Ai\Internal;

use InvalidArgumentException;
use JsonException;
use stdClass;

/**
 * JSON objekt bez asociativních polí: prázdný objekt `{}` zůstane objektem, ne prázdným polem.
 * Pro všechno, co jde poskytovateli tak, jak to přišlo (bloky odpovědi, vstup nástroje, schéma).
 */
final class JsonObject
{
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
}
