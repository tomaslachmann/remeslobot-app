<?php

namespace Tests\Support\Arch;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;

/**
 * Architektonická kontrola modulů v registrech (CLAUDE.md: varianty jako moduly, jádro se
 * podle druhu nevětví). Modul je podsložka `<registr>/<Modul>` doménového modulu; jádro je
 * všechno ostatní v doménovém modulu.
 */
final class RegistryModules
{
    /**
     * Jména modulů: každá třída v podsložce registru s metodou `name()`.
     *
     * @param  list<string>  $registries  složky registrů v doménovém modulu (`Channels`)
     * @return list<string>
     */
    public static function names(string $root, string $namespace, array $registries): array
    {
        $names = [];

        foreach ($registries as $registry) {
            foreach (glob("{$root}/{$registry}/*/*.php") ?: [] as $file) {
                $class = new ReflectionClass("{$namespace}\\{$registry}\\".basename(dirname($file)).'\\'.basename($file, '.php'));

                if ($class->isInstantiable() && $class->hasMethod('name')) {
                    $name = $class->newInstanceWithoutConstructor()->name();
                    $names[] = is_string($name) ? $name : throw new \LogicException("{$class->getName()}::name() nevrací text.");
                }
            }
        }

        return $names;
    }

    /**
     * Soubory jádra, které znají jméno modulu jako hodnotu v kódu (`'sms'`).
     *
     * @param  list<string>  $registries
     * @param  list<string>  $names
     * @return list<string> `soubor: jméno`
     */
    public static function literalsInCore(string $root, array $registries, array $names): array
    {
        $violations = [];

        foreach (self::coreFiles($root, $registries) as $path => $code) {
            foreach ($names as $name) {
                if (str_contains($code, "'{$name}'") || str_contains($code, "\"{$name}\"")) {
                    $violations[] = "{$path}: {$name}";
                }
            }
        }

        return $violations;
    }

    /**
     * Soubory jádra, které odkazují na třídu konkrétního modulu (větvení `instanceof`, přímé
     * volání). Registrovat moduly smí jen `$allowed` (service provider).
     *
     * @param  list<string>  $registries
     * @param  list<string>  $allowed  soubory jádra relativně k root
     * @return list<string>
     */
    public static function moduleClassesInCore(string $root, string $namespace, array $registries, array $allowed): array
    {
        $violations = [];

        foreach (self::coreFiles($root, $registries) as $path => $code) {
            foreach ($registries as $registry) {
                $module = preg_quote("{$namespace}\\{$registry}\\", '~').'[A-Za-z0-9]+\\\\';

                if (! in_array($path, $allowed, true) && preg_match("~{$module}~", $code) === 1) {
                    $violations[] = "{$path}: {$registry}";
                }
            }
        }

        return $violations;
    }

    /**
     * @param  list<string>  $registries
     * @return array<string, string> obsah souborů jádra podle cesty relativně k root
     */
    private static function coreFiles(string $root, array $registries): array
    {
        $modules = '~^('.implode('|', array_map(fn (string $registry) => preg_quote($registry, '~'), $registries)).')/[^/]+/~';
        $files = [];

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
            $path = substr((string) $file->getRealPath(), strlen((string) realpath($root)) + 1);

            if ($file->getExtension() === 'php' && preg_match($modules, $path) !== 1) {
                $files[$path] = (string) file_get_contents((string) $file->getRealPath());
            }
        }

        return $files;
    }
}
