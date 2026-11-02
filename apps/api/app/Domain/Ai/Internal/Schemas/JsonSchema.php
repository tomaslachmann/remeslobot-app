<?php

namespace App\Domain\Ai\Internal\Schemas;

use App\Domain\Ai\Internal\JsonObject;
use App\Domain\Ai\SchemaValidator;
use InvalidArgumentException;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;

/**
 * Kontrola JSON objektu proti JSON Schema (opis/json-schema, draft 2020-12). Jediné místo, kde
 * port validuje: vstup nástroje, odpověď se schématem i veřejné {@see SchemaValidator}.
 */
final class JsonSchema
{
    /**
     * Porušení schématu jako čitelné zprávy `cesta: důvod`; prázdný seznam = JSON schématu odpovídá.
     *
     * @param  string  $schema  JSON Schema (JSON objekt)
     * @param  string  $json  hodnota (musí být JSON objekt)
     * @return list<string>
     *
     * @throws InvalidArgumentException když schéma není JSON objekt
     */
    public static function violations(string $schema, string $json): array
    {
        $compiled = JsonObject::decode($schema, 'Schéma');

        try {
            $value = JsonObject::decode($json, 'Hodnota');
        } catch (InvalidArgumentException $e) {
            return [$e->getMessage()];
        }

        $error = (new Validator)->validate($value, $compiled)->error();

        if ($error === null) {
            return [];
        }

        $violations = [];
        foreach ((new ErrorFormatter)->format($error) as $path => $messages) {
            foreach ((array) $messages as $message) {
                $violations[] = "{$path}: ".(is_string($message) ? $message : JsonObject::encode($message));
            }
        }

        return $violations;
    }
}
