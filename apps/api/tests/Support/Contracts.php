<?php

namespace Tests\Support;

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
        $openApi = getenv('OPENAPI_CONTRACT');
        $root = is_string($openApi) && $openApi !== '' ? dirname($openApi) : __DIR__.'/../../../../packages/contracts';

        return (string) file_get_contents($root.'/'.$path);
    }
}
