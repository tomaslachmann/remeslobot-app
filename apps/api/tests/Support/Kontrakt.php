<?php

namespace Tests\Support;

use Illuminate\Testing\TestResponse;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;
use PHPUnit\Framework\Assert;
use stdClass;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Contract\StrictSchema;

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

    /**
     * @template TResponse of Response
     *
     * @param  TestResponse<TResponse>  $response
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

        $content = $odpoved->content;
        Assert::assertInstanceOf(stdClass::class, $content, "Kontrakt u {$popis} nemá obsah.");
        $media = $content->{'application/json'} ?? null;
        Assert::assertInstanceOf(stdClass::class, $media, "Kontrakt u {$popis} nemá obsah application/json.");
        $schema = $media->schema ?? null;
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
        $soubor = getenv('OPENAPI_CONTRACT');

        return is_string($soubor) && $soubor !== '' ? $soubor : base_path('../../packages/contracts/openapi.json');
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
        $rodic->{(string) $klic} = (new StrictSchema($document, $kopie))->close($schema);

        return $kopie;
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
