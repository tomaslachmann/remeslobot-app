<?php

namespace Tests\Support;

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

    private static function root(): string
    {
        $openApi = getenv('OPENAPI_CONTRACT');

        return is_string($openApi) && $openApi !== '' ? dirname($openApi) : __DIR__.'/../../../../packages/contracts';
    }
}
