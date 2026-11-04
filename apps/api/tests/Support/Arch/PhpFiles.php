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
    /** Kořeny PSR-4 z `composer.json` (`autoload`, `autoload-dev`): složka => jmenný prostor. */
    private const array PSR4 = ['app' => 'App', 'tests' => 'Tests'];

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
     * Jména tříd (i rozhraní a enumů) ze souborů pod `app/…` nebo `tests/…`, seřazená podle cesty.
     * Jestli třída existuje, ověří volající.
     *
     * @return list<string>
     */
    public static function classesUnder(string $dir): array
    {
        return array_map(self::classOf(...), array_keys(self::under($dir)));
    }

    /**
     * Jméno třídy nebo jmenného prostoru podle PSR-4 kořenů z `composer.json` (`App\` = `app/`,
     * `Tests\` = `tests/`): `app/Domain/Rooms/Channels.php` => `App\Domain\Rooms\Channels`,
     * `app/Domain/Rooms` => `App\Domain\Rooms`.
     */
    public static function classOf(string $path): string
    {
        foreach (self::PSR4 as $dir => $namespace) {
            if ($path === $dir || str_starts_with($path, "{$dir}/")) {
                return $namespace.str_replace('/', '\\', substr(preg_replace('/\.php$/', '', $path) ?? $path, strlen($dir)));
            }
        }

        throw new LogicException("Třídy podle PSR-4 jsou jen pod app/ a tests/, ne v {$path}.");
    }
}
