<?php

namespace App\Domain\Ai\Internal\Schemas;

use App\Domain\Ai\Internal\JsonObject;
use App\Domain\Ai\SchemaValidator;
use InvalidArgumentException;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Exceptions\SchemaException;
use Opis\JsonSchema\Validator;
use stdClass;

/**
 * Kontrola JSON objektu proti JSON Schema (opis/json-schema, draft 2020-12). Jediné místo, kde
 * port validuje: vstup nástroje, odpověď se schématem i veřejné {@see SchemaValidator}.
 */
final class JsonSchema
{
    /** Pod tímhle ID se při kompilaci zaregistruje kořen, aby `$ref` v podschématech šly na něj. */
    private const string COMPILE_ID = 'https://schema.invalid/compile.json';

    /** @var array<string, true> otisky schémat, která už kompilací prošla */
    private static array $compiled = [];

    /**
     * Ověří, že schéma jde použít: každé podschéma má platná klíčová slova (typy, regexy v `pattern`,
     * tvar `required`…) a každý `$ref` vede na existující místo. Opis podschémata parsuje líně až při
     * validaci hodnoty, která do nich vede; tady se projdou všechna hned, aby chyba vyskočila při
     * sestavení nástroje nebo schématu odpovědi, ne až po zaplaceném volání.
     *
     * @param  string  $what  co se kompiluje, pro chybovou zprávu
     *
     * @throws InvalidArgumentException když schéma není JSON objekt nebo je neplatné
     */
    public static function compile(string $schema, string $what): stdClass
    {
        $decoded = JsonObject::decode($schema, $what);
        $key = hash('xxh128', $schema);

        if (isset(self::$compiled[$key])) {
            return $decoded;
        }

        $validator = new Validator;
        $validator->resolver()?->registerRaw($decoded, self::COMPILE_ID);

        foreach (array_keys(SchemaTree::nodes($decoded)) as $pointer) {
            $uri = self::COMPILE_ID.'#'.implode('/', array_map(rawurlencode(...), explode('/', $pointer)));

            try {
                // Validace `null` stačí: opis při ní podschéma celé naparsuje a vyřeší jeho `$ref`.
                $validator->uriValidation(null, $uri);
            } catch (SchemaException $e) {
                throw self::invalid($what, $pointer, $e);
            }
        }

        self::$compiled[$key] = true;

        return $decoded;
    }

    /**
     * Jako {@see self::compile()} a navíc pravidla strukturovaného výstupu poskytovatele: `enum` u `type` s víc typy
     * Anthropic odmítne s HTTP 400 („Enum value … does not match declared type“, živá zkouška #1463), proto volitelný
     * výčet patří do `anyOf` s větví `{"type": "null"}`.
     *
     * @throws InvalidArgumentException když schéma není platné nebo pravidla nesplní
     */
    public static function compileStrict(string $schema, string $what): stdClass
    {
        $decoded = self::compile($schema, $what);
        foreach (SchemaTree::nodes($decoded) as $pointer => $node) {
            if (isset($node->enum) && is_array($node->type ?? null) && count($node->type) > 1) {
                throw new InvalidArgumentException("{$what} má v `{$pointer}` výčet u více typů; volitelný výčet patří do `anyOf` s větví `{\"type\": \"null\"}`.");
            }
        }

        return $decoded;
    }

    /**
     * Porušení schématu jako čitelné zprávy `cesta: důvod`; prázdný seznam = JSON schématu odpovídá.
     *
     * @param  string  $schema  JSON Schema (JSON objekt)
     * @param  string  $json  hodnota (musí být JSON objekt)
     * @return list<string>
     *
     * @throws InvalidArgumentException když schéma není JSON objekt nebo je neplatné
     */
    public static function violations(string $schema, string $json): array
    {
        $compiled = self::compile($schema, 'Schéma');

        try {
            $value = JsonObject::decode($json, 'Hodnota');
        } catch (InvalidArgumentException $e) {
            return [$e->getMessage()];
        }

        try {
            $error = (new Validator)->validate($value, $compiled)->error();
        } catch (SchemaException $e) {
            throw self::invalid('Schéma', '', $e);
        }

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

    private static function invalid(string $what, string $pointer, SchemaException $e): InvalidArgumentException
    {
        $where = $pointer === '' ? '' : " v `{$pointer}`";

        return new InvalidArgumentException("{$what} je neplatné{$where}: {$e->getMessage()}", previous: $e);
    }
}
