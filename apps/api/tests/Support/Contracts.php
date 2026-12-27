<?php

namespace Tests\Support;

use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;

/**
 * Soubor ze sdílených kontraktů v `packages/contracts` (čte je i gateway a mobil). V kontejneru
 * je balíček připojený jinam, ukazuje na něj `OPENAPI_CONTRACT`. Nepotřebuje aplikaci, takže
 * funguje i v jednotkových testech.
 */
final class Contracts
{
    /** Obsah souboru, cesta relativně ke kořeni `packages/contracts`. */
    public static function read(string $path): string
    {
        return (string) file_get_contents(self::root().'/'.$path);
    }

    /** Validátor, který schémata s `$id` pod `https://contract.remeslobot/` najde podle cesty v balíčku, i přes `$ref`. */
    public static function validator(): Validator
    {
        $validator = new Validator;
        $validator->resolver()?->registerPrefix('https://contract.remeslobot/', self::root());

        return $validator;
    }

    /**
     * Chyby proti definici kontraktu telefonu (#1008), třeba `open-call#request`.
     *
     * @return array<string, mixed> chyby podle cesty, prázdné = odpovídá
     */
    public static function phoneErrors(string $definition, mixed $data): array
    {
        [$file, $name] = explode('#', $definition);
        $error = self::validator()->validate($data, "https://contract.remeslobot/phone/{$file}.json#/\$defs/{$name}")->error();

        return $error === null ? [] : (new ErrorFormatter)->format($error);
    }

    private static function root(): string
    {
        $openApi = getenv('OPENAPI_CONTRACT');

        return is_string($openApi) && $openApi !== '' ? dirname($openApi) : __DIR__.'/../../../../packages/contracts';
    }
}
