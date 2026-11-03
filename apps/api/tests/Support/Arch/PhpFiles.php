<?php

namespace Tests\Support\Arch;

use FilesystemIterator;
use LogicException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Průchod PHP souborů aplikace pro architektonické testy: jedno místo místo ručních smyček
 * nad `RecursiveDirectoryIterator` v každém testu. Cesty jsou vůči `apps/api` (`app/Domain/…`).
 */
final class PhpFiles
{
    /** Absolutní cesta k `apps/api`. */
    public static function root(): string
    {
        return (string) realpath(dirname(__DIR__, 3));
    }

    /**
     * PHP soubory pod `apps/api/{$dir}` včetně podsložek: cesta vůči `apps/api` => obsah,
     * seřazené podle cesty.
     *
     * @return array<string, string>
     */
    public static function under(string $dir): array
    {
        $root = self::root();
        $files = [];

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("{$root}/{$dir}", FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() === 'php') {
                $files[substr((string) $file->getRealPath(), strlen($root) + 1)] = (string) file_get_contents((string) $file->getRealPath());
            }
        }

        ksort($files);

        return $files;
    }

    /** Odstraní PHP komentáře, ale zachová řetězce a oddělení sousedních tokenů. */
    public static function withoutComments(string $code): string
    {
        return implode('', array_map(
            fn (array|string $token): string => is_array($token)
                ? (in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true) ? ' ' : $token[1])
                : $token,
            token_get_all($code),
        ));
    }

    /**
     * Jména tříd (i rozhraní a enumů) ze souborů pod `app/…`, seřazená podle cesty. Jestli
     * třída existuje, ověří volající.
     *
     * @return list<string>
     */
    public static function classesUnder(string $dir): array
    {
        return array_map(self::classOf(...), array_keys(self::under($dir)));
    }

    /**
     * Jméno třídy nebo jmenného prostoru podle PSR-4 `App\`: `app/Domain/Rooms/Channels.php`
     * => `App\Domain\Rooms\Channels`, `app/Domain/Rooms` => `App\Domain\Rooms`.
     */
    public static function classOf(string $path): string
    {
        if ($path !== 'app' && ! str_starts_with($path, 'app/')) {
            throw new LogicException("Třídy podle PSR-4 App\\ jsou jen pod app/, ne v {$path}.");
        }

        return 'App'.str_replace('/', '\\', substr(preg_replace('/\.php$/', '', $path) ?? $path, strlen('app')));
    }
}
