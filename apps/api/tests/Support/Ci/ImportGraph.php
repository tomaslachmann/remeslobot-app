<?php

namespace Tests\Support\Ci;

use Closure;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Tests\Support\Ci\EntryPoints\EntryPoints;

/**
 * Závislosti souborů `app`, `routes` a `tests` podle odkazů v kódu (#834). Cesty jsou relativní k `$root`.
 *
 * Service provider závislost nepřenáší: odkazuje na všechno, co registruje, a třídy odkazují zpět na jeho
 * konstanty (jména tagů), takže by přes něj byla celá aplikace jedna komponenta a uzávěra by vybrala skoro
 * všechny testy (přehrání 59 PR 2. 12. 2026: u většiny 471 ze 480). Závislosti, které registrace v provideru
 * opravdu vytváří (vazba rozhraní na implementaci, tag a registr), dá {@see ProviderWiring}; co provider změnil,
 * dá {@see self::namedIn()} podle změněných řádků. Kontroler, middleware a příkaz konzole test neimportuje, volá
 * je textem: tuhle závislost dá {@see EntryPoints}. Co používá základ všech testů, dá {@see self::isBase()}.
 */
final class ImportGraph
{
    private const string PROVIDER = 'ServiceProvider.php';

    /**
     * Základ, který běží v každém testu a test na něj neodkazuje: migrace (schéma staví každý test) a
     * `bootstrap/app.php` (middleware, vykreslení výjimek). Jejich změnu řeší pravidla změn; tady jde o kód, který
     * používají.
     */
    private const array BASE = ['database/migrations', 'bootstrap/app.php'];

    /** Průchod všech souborů aplikace pro architektonické pojistky (`PhpFiles`). */
    private const string SCANNER = 'tests/Support/Arch/PhpFiles.php';

    /** Pomůcky schématu: co základ používá přes ně, je taky základ (`CompanyTable` → `RowPolicies`). */
    private const string SUPPORT = 'app/Support/';

    /** @var array<string, list<string>> soubor => soubory, které na něj přímo odkazují */
    private array $users = [];

    /** @var array<string, array<string, string>> soubor => krátké jméno třídy => soubor, na který odkazuje */
    private array $named = [];

    /** @var array<string, list<string>> soubor => řetězcové literály */
    private array $strings = [];

    /** @var array<string, list<string>> soubor => krátká jména tříd, které deklaruje */
    private array $declared = [];

    /** @var array<string, true> soubory jmenované v providerech, ke kterým registrace hranu nedala */
    private array $unwired = [];

    /** @var array<string, true> soubory, které základ používá ({@see self::BASE}) */
    private array $base = [];

    /**
     * @param  list<string>  $paths
     * @param  list<string>  $base  soubory základu
     */
    private function __construct(string $root, array $paths, array $base)
    {
        $references = $classes = $providers = $readers = [];
        foreach ($paths as $path) {
            $code = (string) file_get_contents($root.'/'.$path);
            $found = PhpReferences::of($code);
            if (self::isProvider($path)) {
                $providers[$path] = PhpReferences::statements($code);
            } elseif (str_contains($code, 'tagged(')) {
                $readers[$path] = PhpReferences::statements($code);
            }
            $references[$path] = $found->references;
            $this->strings[$path] = $found->strings;
            $this->declared[$path] = array_map(self::shortName(...), $found->declared);
            foreach ($found->declared as $class) {
                $classes[$class] = $path;
            }
        }
        foreach ($references as $path => $names) {
            $this->users[$path] ??= [];
            foreach (array_unique($names) as $name) {
                $target = $classes[$name] ?? null;
                if ($target === null || $target === $path) {
                    continue;
                }
                $this->named[$path][self::shortName($name)] = $target;
                if (! self::isProvider($path) && ! self::isProvider($target)) {
                    $this->users[$target][] = $path;
                }
            }
        }
        $wiring = new ProviderWiring($providers, $classes, $readers);
        foreach ($wiring->users() as $file => $users) {
            array_push($this->users[$file], ...$users);
        }
        $this->unwired = array_fill_keys($wiring->unwired(), true);
        foreach (EntryPoints::callers($this->declared, $this->strings, RouteUsage::scan($root)) as $entry => $callers) {
            array_push($this->users[$entry], ...$callers);
        }
        // Test, který prochází všechny soubory aplikace (architektonická pojistka v testu Integration), používá každý.
        $scanners = array_values(array_diff($this->dependents([self::SCANNER]), [self::SCANNER]));
        foreach (array_keys($this->users) as $file) {
            if (str_starts_with($file, 'app/')) {
                array_push($this->users[$file], ...$scanners);
            }
        }
        $this->collectBase($root, $base, $classes);
    }

    /** Je `$path` jmenovaný v provideru, ale registrace mu nedala uživatele (posluchač, plánovaná úloha)? */
    public function isUnwired(string $path): bool
    {
        return isset($this->unwired[$path]);
    }

    /** Používá `$path` základ všech testů ({@see self::BASE}), takže se jeho změna týká celé sady? */
    public function isBase(string $path): bool
    {
        return isset($this->base[$path]);
    }

    public static function scan(string $root): self
    {
        return new self($root, self::phpFiles($root, ['app', 'routes', 'tests']), self::phpFiles($root, self::BASE));
    }

    /**
     * @param  list<string>  $locations  složky nebo soubory od `$root`
     * @return list<string>
     */
    private static function phpFiles(string $root, array $locations): array
    {
        $paths = [];
        foreach ($locations as $location) {
            if (is_file($root.'/'.$location)) {
                $paths[] = $location;
            } elseif (is_dir($root.'/'.$location)) {
                /** @var SplFileInfo $file */
                foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/'.$location, RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
                    if ($file->getExtension() === 'php') {
                        $paths[] = substr($file->getPathname(), strlen($root) + 1);
                    }
                }
            }
        }

        return $paths;
    }

    /**
     * Soubory, na které základ přímo odkazuje, a pomůcky v `app/Support`, které ty pomůcky používají.
     *
     * @param  list<string>  $base
     * @param  array<string, string>  $classes  plné jméno třídy => soubor
     */
    private function collectBase(string $root, array $base, array $classes): void
    {
        $pending = [];
        foreach ($base as $path) {
            foreach (PhpReferences::of((string) file_get_contents($root.'/'.$path))->references as $name) {
                if (isset($classes[$name])) {
                    $pending[] = $classes[$name];
                }
            }
        }
        while (($path = array_pop($pending)) !== null) {
            if (! isset($this->base[$path])) {
                $this->base[$path] = true;
                array_push($pending, ...array_values(array_filter($this->named[$path] ?? [], fn (string $used) => str_starts_with($used, self::SUPPORT))));
            }
        }
    }

    /** @return list<string> všechny testy Integration */
    public function integrationTests(): array
    {
        return array_values(array_filter(
            array_keys($this->users),
            fn (string $path) => str_starts_with($path, 'tests/Integration/') && str_ends_with($path, 'Test.php'),
        ));
    }

    /**
     * Soubory, které na některý z `$changed` odkazují přes libovolně dlouhou cestu, včetně `$changed` samotných.
     *
     * @param  list<string>  $changed
     * @return list<string>
     */
    public function dependents(array $changed): array
    {
        $seen = array_fill_keys($changed, true);
        $pending = $changed;
        while (($path = array_pop($pending)) !== null) {
            foreach ($this->users[$path] ?? [] as $user) {
                if (! isset($seen[$user])) {
                    $seen[$user] = true;
                    $pending[] = $user;
                }
            }
        }

        return array_keys($seen);
    }

    /**
     * Soubory, na které `$path` odkazuje a jejichž třída je jménem v `$text` (změněné řádky souboru).
     *
     * @return list<string>
     */
    public function namedIn(string $path, string $text): array
    {
        preg_match_all('/\b[A-Z]\w*\b/', $text, $words);

        return array_values(array_unique(array_values(array_intersect_key($this->named[$path] ?? [], array_flip($words[0])))));
    }

    /**
     * Soubory PHP ve složce `$directory` (bez podsložek): kód, který čte data ležící vedle něj.
     *
     * @return list<string>
     */
    public function phpIn(string $directory): array
    {
        return array_values(array_filter(array_keys($this->users), fn (string $path) => dirname($path) === $directory));
    }

    /**
     * Soubory s řetězcovým literálem, pro který `$matches` platí.
     *
     * @param  Closure(string): bool  $matches
     * @return list<string>
     */
    public function withString(Closure $matches): array
    {
        return array_keys(array_filter($this->strings, fn (array $strings) => array_any($strings, $matches)));
    }

    /**
     * Soubory aplikace, které deklarují třídu s krátkým jménem, pro které `$matches` platí.
     *
     * @param  Closure(string): bool  $matches
     * @return list<string>
     */
    public function declaring(Closure $matches): array
    {
        return array_keys(array_filter($this->declared, fn (array $names) => array_any($names, $matches)));
    }

    private static function isProvider(string $path): bool
    {
        return str_ends_with($path, self::PROVIDER);
    }

    private static function shortName(string $class): string
    {
        $segments = explode('\\', $class);

        return end($segments);
    }
}
