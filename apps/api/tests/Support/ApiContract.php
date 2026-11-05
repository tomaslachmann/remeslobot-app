<?php

namespace Tests\Support;

use Illuminate\Testing\TestResponse;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;
use PHPUnit\Framework\Assert;
use stdClass;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Contract\JsonPointer;
use Tests\Support\Contract\StrictSchema;

/**
 * Ověří skutečnou odpověď API proti commitnutému kontraktu v `packages/contracts`.
 * Kontrakt tak popisuje, co API opravdu vrací, ne jen anotace (ADR 0035).
 *
 * Objektová schémata se při ověřování uzavřou (`unevaluatedProperties: false`),
 * takže pole, které kontrakt nezná, odpověď shodí. Uzavírá se jen kopie
 * kontraktu v paměti, soubor zůstává beze změny.
 */
final class ApiContract
{
    private const ID = 'https://contract.remeslobot/openapi.json';

    /**
     * @template TResponse of Response
     *
     * @param  TestResponse<TResponse>  $response
     * @param  string|null  $file  kontrakt; výchozí je `OPENAPI_CONTRACT`, jinak commitnutý `packages/contracts/openapi.json`
     */
    public static function matches(TestResponse $response, string $method, string $path, ?string $file = null): void
    {
        $document = self::document($file ?? self::defaultFile());
        $method = strtolower($method);
        $status = (string) $response->getStatusCode();
        $label = strtoupper($method)." {$path} ({$status})";

        $operation = $document->paths->{$path}->{$method} ?? null;
        Assert::assertInstanceOf(stdClass::class, $operation, "Kontrakt nezná {$label}. Spusť pnpm contracts.");
        $responses = $operation->responses ?? null;
        Assert::assertInstanceOf(stdClass::class, $responses, "Kontrakt nemá odpovědi pro {$label}.");
        Assert::assertObjectHasProperty($status, $responses, "Kontrakt nezná odpověď {$label}.");

        [$declared, $pointer] = self::resolveReference($document, $responses->{$status}, ['paths', $path, $method, 'responses', $status]);

        if (! isset($declared->content)) {
            Assert::assertSame('', (string) $response->getContent(), "Kontrakt u {$label} nečeká tělo, odpověď ho má.");

            return;
        }

        $content = $declared->content;
        Assert::assertInstanceOf(stdClass::class, $content, "Kontrakt u {$label} nemá obsah.");
        $media = $content->{'application/json'} ?? null;
        Assert::assertInstanceOf(stdClass::class, $media, "Kontrakt u {$label} nemá obsah application/json.");
        $schema = $media->schema ?? null;
        Assert::assertNotNull($schema, "Kontrakt u {$label} nemá schéma pro application/json.");

        $pointer = [...$pointer, 'content', 'application/json', 'schema'];
        $strict = self::strictCopy($document, $pointer, $schema);

        $validator = new Validator;
        $validator->resolver()?->registerRaw($strict, self::ID);
        $result = $validator->validate(json_decode((string) $response->getContent()), self::ID.JsonPointer::encode($pointer));

        Assert::assertTrue(
            $result->isValid(),
            "Odpověď {$label} neodpovídá kontraktu: ".json_encode(
                $result->error() !== null ? (new ErrorFormatter)->format($result->error()) : [],
                JSON_UNESCAPED_UNICODE,
            ),
        );
    }

    private static function defaultFile(): string
    {
        $file = getenv('OPENAPI_CONTRACT');

        return is_string($file) && $file !== '' ? $file : base_path('../../packages/contracts/openapi.json');
    }

    private static function document(string $file): stdClass
    {
        Assert::assertTrue(is_file($file), "Kontrakt {$file} chybí. Spusť pnpm contracts, nebo nastav OPENAPI_CONTRACT.");

        $document = json_decode((string) file_get_contents($file), flags: JSON_THROW_ON_ERROR);
        Assert::assertInstanceOf(stdClass::class, $document, "Kontrakt {$file} není objekt OpenAPI.");

        return $document;
    }

    /**
     * Odpověď může být odkaz (`$ref`) do `components/responses`; vrátí cílový objekt a jeho umístění.
     *
     * @param  list<string>  $pointer
     * @return array{stdClass, list<string>}
     */
    private static function resolveReference(stdClass $document, mixed $declared, array $pointer): array
    {
        $seen = [];

        while ($declared instanceof stdClass && isset($declared->{'$ref'})) {
            $ref = $declared->{'$ref'};
            Assert::assertIsString($ref);
            Assert::assertNotContains($ref, $seen, "Kontrakt má cyklický odkaz {$ref}.");
            $seen[] = $ref;

            $pointer = JsonPointer::segments($ref);
            $declared = JsonPointer::find($document, $pointer);
        }

        Assert::assertInstanceOf(stdClass::class, $declared, 'Odpověď v kontraktu '.JsonPointer::encode($pointer).' není objekt.');

        return [$declared, $pointer];
    }

    /**
     * Kopie kontraktu, ve které je schéma odpovědi na `$pointer` uzavřené.
     *
     * @param  list<string>  $pointer
     */
    private static function strictCopy(stdClass $document, array $pointer, mixed $schema): stdClass
    {
        $copy = unserialize(serialize($document));
        Assert::assertInstanceOf(stdClass::class, $copy);

        $key = array_pop($pointer);
        $parent = JsonPointer::find($copy, $pointer);
        Assert::assertInstanceOf(stdClass::class, $parent);
        $parent->{(string) $key} = (new StrictSchema($document, $copy))->close($schema);

        return $copy;
    }
}
