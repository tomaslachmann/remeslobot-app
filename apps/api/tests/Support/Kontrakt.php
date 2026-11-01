<?php

namespace Tests\Support;

use Illuminate\Testing\TestResponse;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;
use PHPUnit\Framework\Assert;
use Symfony\Component\HttpFoundation\Response;

/**
 * Ověří skutečnou odpověď API proti commitnutému kontraktu v `packages/contracts`.
 * Kontrakt tak popisuje, co API opravdu vrací, ne jen anotace (ADR 0035).
 */
final class Kontrakt
{
    private const ID = 'https://kontrakt.remeslobot/openapi.json';

    /**
     * @param  TestResponse<Response>  $response
     */
    public static function odpovida(TestResponse $response, string $method, string $path): void
    {
        $document = self::document();
        $status = (string) $response->getStatusCode();
        $operation = $document->paths->{$path}->{strtolower($method)} ?? null;

        Assert::assertNotNull($operation, "Kontrakt nezná {$method} {$path}. Spusť pnpm contracts.");
        Assert::assertObjectHasProperty($status, $operation->responses, "Kontrakt nezná odpověď {$status} pro {$method} {$path}.");

        $pointer = '#/paths/'.self::escape($path).'/'.strtolower($method).'/responses/'.$status.'/content/application~1json/schema';
        $validator = new Validator;
        $validator->resolver()?->registerRaw($document, self::ID);

        $result = $validator->validate(json_decode((string) $response->getContent()), self::ID.$pointer);

        Assert::assertTrue(
            $result->isValid(),
            "Odpověď {$method} {$path} neodpovídá kontraktu: ".json_encode(
                $result->error() !== null ? (new ErrorFormatter)->format($result->error()) : [],
                JSON_UNESCAPED_UNICODE,
            ),
        );
    }

    private static function document(): object
    {
        $path = env('OPENAPI_CONTRACT', base_path('../../packages/contracts/openapi.json'));
        $json = file_get_contents(is_string($path) ? $path : '');
        Assert::assertIsString($json, 'Kontrakt chybí. Spusť pnpm contracts.');

        $document = json_decode($json, flags: JSON_THROW_ON_ERROR);
        Assert::assertIsObject($document);

        return $document;
    }

    private static function escape(string $path): string
    {
        return str_replace(['~', '/'], ['~0', '~1'], $path);
    }
}
