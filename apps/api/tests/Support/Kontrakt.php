<?php

namespace Tests\Support;

use Illuminate\Testing\TestResponse;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;
use PHPUnit\Framework\Assert;
use stdClass;
use Symfony\Component\HttpFoundation\Response;

/**
 * Ověří skutečnou odpověď API proti commitnutému kontraktu v `packages/contracts`.
 * Kontrakt tak popisuje, co API opravdu vrací, ne jen anotace (ADR 0035).
 *
 * Objektová schémata se při ověřování uzavřou (`unevaluatedProperties: false`),
 * takže pole, které kontrakt nezná, odpověď shodí. Uzavírá se jen kopie
 * kontraktu v paměti, soubor zůstává beze změny.
 */
final class Kontrakt
{
    private const ID = 'https://kontrakt.remeslobot/openapi.json';

    private const V_MISTE = ['allOf', 'anyOf', 'oneOf'];

    private const PODMINKY = ['if', 'then', 'else'];

    private const POTOMEK = ['items', 'additionalProperties', 'contains', 'unevaluatedItems'];

    private const POLE_POTOMKU = ['prefixItems'];

    private const MAPY_POTOMKU = ['properties', 'patternProperties'];

    /**
     * @param  TestResponse<Response>  $response
     * @param  string|null  $soubor  kontrakt; výchozí je `OPENAPI_CONTRACT`, jinak commitnutý `packages/contracts/openapi.json`
     */
    public static function odpovida(TestResponse $response, string $method, string $path, ?string $soubor = null): void
    {
        $document = self::document($soubor ?? self::vychoziSoubor());
        $method = strtolower($method);
        $status = (string) $response->getStatusCode();
        $popis = strtoupper($method)." {$path} ({$status})";

        $operation = $document->paths->{$path}->{$method} ?? null;
        Assert::assertInstanceOf(stdClass::class, $operation, "Kontrakt nezná {$popis}. Spusť pnpm contracts.");
        $responses = $operation->responses ?? null;
        Assert::assertInstanceOf(stdClass::class, $responses, "Kontrakt nemá odpovědi pro {$popis}.");
        Assert::assertObjectHasProperty($status, $responses, "Kontrakt nezná odpověď {$popis}.");

        [$odpoved, $ukazatel] = self::rozbal($document, $responses->{$status}, ['paths', $path, $method, 'responses', $status]);

        if (! isset($odpoved->content)) {
            Assert::assertSame('', (string) $response->getContent(), "Kontrakt u {$popis} nečeká tělo, odpověď ho má.");

            return;
        }

        $schema = $odpoved->content->{'application/json'}->schema ?? null;
        Assert::assertNotNull($schema, "Kontrakt u {$popis} nemá schéma pro application/json.");

        $ukazatel = [...$ukazatel, 'content', 'application/json', 'schema'];
        $prisny = self::prisnaKopie($document, $ukazatel, $schema);

        $validator = new Validator;
        $validator->resolver()?->registerRaw($prisny, self::ID);
        $result = $validator->validate(json_decode((string) $response->getContent()), self::ID.self::ukazatel($ukazatel));

        Assert::assertTrue(
            $result->isValid(),
            "Odpověď {$popis} neodpovídá kontraktu: ".json_encode(
                $result->error() !== null ? (new ErrorFormatter)->format($result->error()) : [],
                JSON_UNESCAPED_UNICODE,
            ),
        );
    }

    private static function vychoziSoubor(): string
    {
        $soubor = env('OPENAPI_CONTRACT', base_path('../../packages/contracts/openapi.json'));

        return is_string($soubor) ? $soubor : '';
    }

    private static function document(string $soubor): stdClass
    {
        Assert::assertTrue(is_file($soubor), "Kontrakt {$soubor} chybí. Spusť pnpm contracts, nebo nastav OPENAPI_CONTRACT.");

        $document = json_decode((string) file_get_contents($soubor), flags: JSON_THROW_ON_ERROR);
        Assert::assertInstanceOf(stdClass::class, $document, "Kontrakt {$soubor} není objekt OpenAPI.");

        return $document;
    }

    /**
     * Odpověď může být odkaz (`$ref`) do `components/responses`; vrátí cílový objekt a jeho umístění.
     *
     * @param  list<string>  $ukazatel
     * @return array{stdClass, list<string>}
     */
    private static function rozbal(stdClass $document, mixed $odpoved, array $ukazatel): array
    {
        $videne = [];

        while ($odpoved instanceof stdClass && isset($odpoved->{'$ref'})) {
            $ref = $odpoved->{'$ref'};
            Assert::assertIsString($ref);
            Assert::assertNotContains($ref, $videne, "Kontrakt má cyklický odkaz {$ref}.");
            $videne[] = $ref;

            $ukazatel = self::segmenty($ref);
            $odpoved = self::najdi($document, $ukazatel);
        }

        Assert::assertInstanceOf(stdClass::class, $odpoved, 'Odpověď v kontraktu '.self::ukazatel($ukazatel).' není objekt.');

        return [$odpoved, $ukazatel];
    }

    /**
     * Kopie kontraktu, ve které je schéma odpovědi na `$ukazatel` uzavřené.
     *
     * @param  list<string>  $ukazatel
     */
    private static function prisnaKopie(stdClass $document, array $ukazatel, mixed $schema): stdClass
    {
        $kopie = unserialize(serialize($document));
        Assert::assertInstanceOf(stdClass::class, $kopie);

        $klic = array_pop($ukazatel);
        $rodic = self::najdi($kopie, $ukazatel);
        Assert::assertInstanceOf(stdClass::class, $rodic);
        $rodic->{(string) $klic} = self::uzavri($schema, $document, false, []);

        return $kopie;
    }

    /**
     * Uzavře schéma i všechna schémata pod ním. Odkazy se vloží na místo (jako člen `allOf`),
     * aby se sdílené komponenty uzavíraly podle místa použití, ne v kontraktu.
     *
     * Schéma vložené „na místě“ (člen `allOf`/`anyOf`/`oneOf`, cíl `$ref`, `if`/`then`/`else`)
     * zůstává otevřené: vlastnosti vyhodnocuje společně s rodičem a uzavře je až rodič.
     * Cyklický odkaz zůstane odkazem do kontraktu, a tedy otevřený.
     *
     * @param  list<string>  $odkazy  odkazy, které se právě vkládají
     */
    private static function uzavri(mixed $schema, stdClass $document, bool $naMiste, array $odkazy): mixed
    {
        if (! $schema instanceof stdClass) {
            return $schema;
        }

        $schema = clone $schema;
        $ref = $schema->{'$ref'} ?? null;

        if (is_string($ref) && str_starts_with($ref, '#/') && ! in_array($ref, $odkazy, true)) {
            unset($schema->{'$ref'});
            $cil = self::najdi($document, self::segmenty($ref));
            $schema->allOf = [...(is_array($schema->allOf ?? null) ? $schema->allOf : []), $cil];
            $odkazy = [...$odkazy, $ref];
        }

        foreach (self::V_MISTE as $klic) {
            if (is_array($schema->{$klic} ?? null)) {
                $schema->{$klic} = array_map(fn (mixed $clen) => self::uzavri($clen, $document, true, $odkazy), $schema->{$klic});
            }
        }

        foreach (self::PODMINKY as $klic) {
            if (isset($schema->{$klic})) {
                $schema->{$klic} = self::uzavri($schema->{$klic}, $document, true, $odkazy);
            }
        }

        foreach (self::POTOMEK as $klic) {
            if (isset($schema->{$klic})) {
                $schema->{$klic} = self::uzavri($schema->{$klic}, $document, false, $odkazy);
            }
        }

        foreach (self::POLE_POTOMKU as $klic) {
            if (is_array($schema->{$klic} ?? null)) {
                $schema->{$klic} = array_map(fn (mixed $potomek) => self::uzavri($potomek, $document, false, $odkazy), $schema->{$klic});
            }
        }

        foreach (self::MAPY_POTOMKU as $klic) {
            if (($schema->{$klic} ?? null) instanceof stdClass) {
                $mapa = new stdClass;
                foreach ((array) $schema->{$klic} as $nazev => $potomek) {
                    $mapa->{$nazev} = self::uzavri($potomek, $document, false, $odkazy);
                }
                $schema->{$klic} = $mapa;
            }
        }

        if (! $naMiste && self::jeObjektove($schema) && ! isset($schema->additionalProperties) && ! isset($schema->unevaluatedProperties)) {
            $schema->unevaluatedProperties = false;
        }

        return $schema;
    }

    private static function jeObjektove(stdClass $schema): bool
    {
        $type = $schema->type ?? null;

        return $type === 'object'
            || (is_array($type) && in_array('object', $type, true))
            || isset($schema->properties)
            || isset($schema->patternProperties)
            || isset($schema->allOf)
            || isset($schema->anyOf)
            || isset($schema->oneOf);
    }

    /**
     * @param  list<string>  $segmenty
     */
    private static function najdi(stdClass $document, array $segmenty): mixed
    {
        $uzel = $document;

        foreach ($segmenty as $segment) {
            if ($uzel instanceof stdClass && property_exists($uzel, $segment)) {
                $uzel = $uzel->{$segment};
            } elseif (is_array($uzel) && ctype_digit($segment) && array_key_exists((int) $segment, $uzel)) {
                $uzel = $uzel[(int) $segment];
            } else {
                Assert::fail('Kontrakt nemá '.self::ukazatel($segmenty).'.');
            }
        }

        return $uzel;
    }

    /**
     * @return list<string>
     */
    private static function segmenty(string $ref): array
    {
        Assert::assertStringStartsWith('#/', $ref, "Kontrakt odkazuje mimo sebe: {$ref}.");

        return array_map(
            fn (string $segment) => str_replace(['~1', '~0'], ['/', '~'], rawurldecode($segment)),
            explode('/', substr($ref, 2)),
        );
    }

    /**
     * JSON Pointer jako fragment URI: `~` a `/` podle RFC 6901, zbytek (třeba `{}` v cestě) podle RFC 3986.
     *
     * @param  list<string>  $segmenty
     */
    private static function ukazatel(array $segmenty): string
    {
        return '#/'.implode('/', array_map(
            fn (string $segment) => rawurlencode(str_replace(['~', '/'], ['~0', '~1'], $segment)),
            $segmenty,
        ));
    }
}
