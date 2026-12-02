<?php

namespace Tests\Support\Ci;

use Closure;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Závislosti souborů `app`, `routes` a `tests` podle odkazů v kódu (#834). Cesty jsou relativní k `$root`.
 *
 * Service provider závislost nepřenáší: odkazuje na všechno, co registruje, a třídy odkazují zpět na jeho
 * konstanty (jména tagů), takže by přes něj byla celá aplikace jedna komponenta a uzávěra by vybrala skoro
 * všechny testy (přehrání 59 PR 2. 12. 2026: u většiny 471 ze 480). Závislosti, které registrace v provideru
 * opravdu vytváří (vazba rozhraní na implementaci, tag a registr), dá {@see ProviderWiring}; co provider změnil,
 * dá {@see self::namedIn()} podle změněných řádků. Kontroler test neimportuje, test volá jeho adresu: tuhle
 * závislost dá {@see RouteUsage}.
 */
final class ImportGraph
{
    private const string PROVIDER = 'ServiceProvider.php';

    private const string CONTROLLERS = 'app/Http/Controllers/';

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

    /** @param  list<string>  $paths */
    private function __construct(string $root, array $paths)
    {
        $references = $classes = $providers = [];
        foreach ($paths as $path) {
            $code = (string) file_get_contents($root.'/'.$path);
            $found = PhpReferences::of($code);
            if (self::isProvider($path)) {
                $providers[$path] = PhpReferences::statements($code);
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
        $wiring = new ProviderWiring($providers, $classes);
        foreach ($wiring->users() as $file => $users) {
            array_push($this->users[$file], ...$users);
        }
        $this->unwired = array_fill_keys($wiring->unwired(), true);
        $this->linkControllers(RouteUsage::scan($root));
    }

    /** Je `$path` jmenovaný v provideru, ale registrace mu nedala uživatele (posluchač, plánovaná úloha)? */
    public function isUnwired(string $path): bool
    {
        return isset($this->unwired[$path]);
    }

    public static function scan(string $root): self
    {
        $paths = [];
        foreach (['app', 'routes', 'tests'] as $directory) {
            $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/'.$directory, RecursiveDirectoryIterator::SKIP_DOTS));
            /** @var SplFileInfo $file */
            foreach ($files as $file) {
                if ($file->getExtension() === 'php') {
                    $paths[] = substr($file->getPathname(), strlen($root) + 1);
                }
            }
        }

        return new self($root, $paths);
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

    /** Testy, které volají adresu kontroleru, jeho uživatelé stejně jako testy, které ho importují. */
    private function linkControllers(RouteUsage $routes): void
    {
        $tests = $this->integrationTests();
        foreach ($this->declared as $path => $names) {
            if (! str_starts_with($path, self::CONTROLLERS) || $names === []) {
                continue;
            }
            $segments = $routes->segmentsFor($names[0]);
            foreach ($tests as $test) {
                if (array_any($this->strings[$test], fn (string $string) => array_any($segments, fn (string $segment) => RouteUsage::hits($string, $segment)))) {
                    $this->users[$path][] = $test;
                }
            }
        }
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
