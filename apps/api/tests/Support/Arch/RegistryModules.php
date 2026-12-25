<?php

namespace Tests\Support\Arch;

use ReflectionClass;

/**
 * Architektonická kontrola modulů v registrech (CLAUDE.md: varianty jako moduly, jádro se
 * podle druhu nevětví). Modul je podsložka `<registr>/<Modul>` doménového modulu; jádro je
 * všechno ostatní v doménovém modulu. Doménový modul se zadává cestou vůči `apps/api`
 * (`app/Domain/Rooms`), jmenný prostor z ní plyne podle PSR-4.
 */
final class RegistryModules
{
    /**
     * Jména modulů: každá třída v podsložce registru s metodou `name()`.
     *
     * @param  list<string>  $registries  složky registrů v doménovém modulu (`Channels`)
     * @param  class-string|null  $contract  rozhraní registru, když v jeho složce bydlí i moduly jiného registru
     * @return list<string>
     */
    public static function names(string $dir, array $registries, ?string $contract = null): array
    {
        $names = [];

        foreach ($registries as $registry) {
            $modules = '~^'.preg_quote("{$dir}/{$registry}/", '~').'[^/]+/[^/]+$~';

            foreach (preg_grep($modules, array_keys(PhpFiles::under("{$dir}/{$registry}"))) ?: [] as $path) {
                $class = new ReflectionClass(PhpFiles::classOf($path));

                if ($class->isInstantiable() && $class->hasMethod('name') && ($contract === null || $class->isSubclassOf($contract))) {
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
    public static function literalsInCore(string $dir, array $registries, array $names): array
    {
        return self::literalsIn(self::coreFiles($dir, $registries), $names);
    }

    /**
     * Soubory jádra (cesta => kód, jádro vybírá volající), které znají jméno modulu jako hodnotu
     * v kódu. `$keys` povolí jménu v daném souboru jen pozici klíče strukturovaných dat
     * (`['day']`, `'day' =>`), když se pole jmenuje stejně jako modul; jinde ho test chytí.
     *
     * @param  array<string, string>  $files
     * @param  list<string>  $names
     * @param  array<string, list<string>>  $keys  cesta => jména povolená jako klíč
     * @return list<string> `soubor: jméno`
     */
    public static function literalsIn(array $files, array $names, array $keys = []): array
    {
        $violations = [];

        foreach ($files as $path => $code) {
            foreach ($names as $name) {
                $rest = in_array($name, $keys[$path] ?? [], true) ? self::withoutKey($code, $name) : $code;

                if (str_contains($rest, "'{$name}'") || str_contains($rest, "\"{$name}\"")) {
                    $violations[] = "{$path}: {$name}";
                }
            }
        }

        return $violations;
    }

    /** Kód bez výskytů `$name` na pozici klíče: index `['day']` a klíč pole `'day' =>`. */
    private static function withoutKey(string $code, string $name): string
    {
        $quoted = fn (int $group) => "(['\"])".preg_quote($name, '~')."\\{$group}";

        return (string) preg_replace('~\[\s*'.$quoted(1).'\s*\]|'.$quoted(2).'\s*=>~', '', $code);
    }

    /**
     * Soubory jádra, které odkazují na třídu konkrétního modulu (větvení `instanceof`, přímé
     * volání). Registrovat moduly smí jen `$allowed` (service provider).
     *
     * @param  list<string>  $registries
     * @param  list<string>  $allowed  soubory jádra relativně k `$dir`
     * @return list<string> `soubor: registr/varianta/třída`
     */
    public static function moduleClassesInCore(string $dir, array $registries, array $allowed): array
    {
        $namespace = PhpFiles::classOf($dir);
        $violations = [];

        foreach (self::coreFiles($dir, $registries) as $path => $code) {
            if (in_array($path, $allowed, true)) {
                continue;
            }

            // Jména přeložená podle `namespace` a `use`: i relativní odkaz a skupinový import.
            $classes = array_unique(array_column(ClassReferences::in($code), 'class'));

            foreach ($registries as $registry) {
                $prefix = "{$namespace}\\".str_replace('/', '\\', $registry).'\\';

                foreach ($classes as $class) {
                    $reference = stripos($class, $prefix) === 0 ? substr($class, strlen($prefix)) : '';

                    // Třída přímo ve složce registru (rozhraní, registr) variantou není.
                    if (str_contains($reference, '\\')) {
                        $violations[] = "{$path}: {$registry}/".str_replace('\\', '/', $reference);
                    }
                }
            }
        }

        return $violations;
    }

    /**
     * @param  list<string>  $registries
     * @return array<string, string> obsah souborů jádra podle cesty relativně k `$dir`
     */
    private static function coreFiles(string $dir, array $registries): array
    {
        $modules = '~^('.implode('|', array_map(fn (string $registry) => preg_quote($registry, '~'), $registries)).')/[^/]+/~';
        $files = [];

        foreach (PhpFiles::under($dir) as $path => $code) {
            $path = substr($path, strlen($dir) + 1);

            if (preg_match($modules, $path) !== 1) {
                $files[$path] = $code;
            }
        }

        return $files;
    }
}
