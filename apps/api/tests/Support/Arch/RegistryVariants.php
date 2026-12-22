<?php

namespace Tests\Support\Arch;

use App\Support\Registry\NamedRegistry;
use LogicException;
use ReflectionClass;

/**
 * Varianty pojmenovaných registrů ({@see NamedRegistry}) podle umístění: varianta je složka
 * s třídou modulu (implementuje rozhraní registru) uvnitř složky variant registru a patří do ní
 * všechno pod ní. Cesty jsou vůči `app/Domain`.
 */
final class RegistryVariants
{
    /** Registry, jejichž varianty neleží v podsložkách složky registru: registr => složka variant. */
    private const array FOLDERS = [
        'Contacts/Classification/ContactClassifier.php' => 'Contacts/Classification/Rules',
        'Evals/Cases/CaseKinds.php' => 'Evals/Kinds',
        'Files/Scanning/VirusScanners.php' => 'Files/Scanning/Scanners',
        'Proposals/Types/Question/QuestionContents.php' => 'Proposals/Types/Question/Contents',
    ];

    /** Ovladače AI leží v různých složkách a hlídá je vlastní test podle rozhraní. */
    private const array SKIPPED = ['Ai/Internal/Drivers.php'];

    /**
     * @return array<string, string> soubor registru => složka jeho variant
     */
    public static function folders(): array
    {
        $folders = [];

        foreach (array_keys(PhpFiles::under('app')) as $path) {
            if (! is_subclass_of(PhpFiles::classOf($path), NamedRegistry::class)) {
                continue;
            }

            if (! str_starts_with($path, 'app/Domain/')) {
                throw new LogicException("Registr {$path} musí ležet v doméně (app/Domain).");
            }

            $registry = substr($path, strlen('app/Domain/'));

            if (! in_array($registry, self::SKIPPED, true)) {
                $folders[$registry] = self::FOLDERS[$registry] ?? dirname($registry);
            }
        }

        return $folders;
    }

    /**
     * Třídy všech variant: třída malými písmeny => varianta (`Rules/Kinds/Tone`). Varianta
     * přímo ve složce variant (bez vlastní podsložky) je jen třída modulu sama.
     *
     * @return array<string, string>
     */
    public static function classes(): array
    {
        static $classes = null;

        return $classes ??= self::scan();
    }

    /** @return array<string, string> */
    private static function scan(): array
    {
        $classes = [];

        foreach (self::folders() as $registry => $folder) {
            $type = self::type(PhpFiles::classOf("app/Domain/{$registry}"));
            $files = array_keys(PhpFiles::under("app/Domain/{$folder}"));

            foreach ($files as $path) {
                $class = PhpFiles::classOf($path);

                if (dirname($path) === "app/Domain/{$folder}" && $folder === dirname($registry)) {
                    continue;
                }

                if (! is_subclass_of($class, $type) || ! (new ReflectionClass($class))->isInstantiable()) {
                    continue;
                }

                $variant = dirname($path) === "app/Domain/{$folder}" ? substr($path, 0, -strlen('.php')) : dirname($path);

                foreach (preg_grep('~^'.preg_quote($variant, '~').'[/.]~', $files) ?: [] as $member) {
                    $classes[strtolower(PhpFiles::classOf($member))] ??= substr($variant, strlen('app/Domain/'));
                }
            }
        }

        return $classes;
    }

    /**
     * Odkazy na třídy variant ze souborů mimo doménu varianty (cesta => kód, cesty vůči `apps/api`).
     * Import sám odkazem není. `implements` rozhraní varianty taky ne: třída se k variantě hlásí
     * sama (značka) nebo plní její port a nikdo se podle druhu nevětví. Service provider smí třídu varianty použít
     * ({@see ClassReferences::USED}): tak modul z cizí domény registruje; jméno ani větvení mu to nepovoluje.
     *
     * @param  array<string, string>  $files
     * @return array<string, array<string, list<string>>> soubor => varianta => způsob každého výskytu ({@see ClassReferences})
     */
    public static function foreign(array $files): array
    {
        $variants = self::classes();
        $found = [];

        foreach ($files as $path => $code) {
            foreach (ClassReferences::in($code) as ['class' => $class, 'use' => $use]) {
                $variant = $variants[strtolower($class)] ?? null;
                [$domain] = explode('/', $variant ?? '', 2);

                if ($variant === null || str_starts_with($path, "app/Domain/{$domain}/") || $use === ClassReferences::IMPORTED
                    || ($use === ClassReferences::DECLARED && interface_exists($class))
                    || ($use === ClassReferences::USED && str_ends_with($path, 'ServiceProvider.php'))) {
                    continue;
                }

                $uses = [...$found[$path][$variant] ?? [], $use];
                sort($uses);
                $found[$path][$variant] = $uses;
            }

            if (isset($found[$path])) {
                ksort($found[$path]);
            }
        }

        return $found;
    }

    /**
     * Rozhraní modulů registru.
     *
     * @param  class-string  $registry
     * @return class-string
     */
    private static function type(string $registry): string
    {
        $class = new ReflectionClass($registry);

        return $class->getMethod('type')->invoke($class->newInstanceWithoutConstructor());
    }
}
