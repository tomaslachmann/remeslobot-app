<?php

namespace Tests\Support\Ci;

/**
 * Které testy Integration pustit na PR podle změněných souborů (#834): ty, které změněný kód používají přes
 * libovolně dlouhou cestu odkazů ({@see ImportGraph::dependents()}). Celá sada běží na `main`, takže výběr může
 * minout test; co nejde spolehlivě přiřadit, spustí celou sadu.
 */
final readonly class AffectedIntegrationTests
{
    private const string API = 'apps/api/';

    /** Změna mimo API, která mění prostředí testů. */
    private const array ENVIRONMENT = ['.github/', 'docker/', 'docker-compose.yml'];

    /** Základ testů, na který se neodkazuje jménem. */
    private const array TEST_FOUNDATION = ['tests/Pest.php', 'tests/TestCase.php'];

    /** Kód, který platí pro celou aplikaci a na který se neodkazuje (registrace, middleware). */
    private const array APPLICATION_WIDE = ['app/Providers/', 'app/Http/Middleware/'];

    /**
     * Vrstva HTTP: test volá adresu, ne kontroler, takže ji graf odkazů nevidí; pustí testy své domény,
     * dokud výběr neumí routy a adresy v testech.
     */
    private const string HTTP_LAYER = '#^app/Http/(?:Controllers|Resources|Requests|OpenApi)/([A-Z]\w+)/#';

    /** Seznam výjimek slepého fake: změna řádku se týká jen testu, který jmenuje. */
    private const string BLIND_FAKE_EXCEPTIONS = 'tests/blind-fake-exceptions.json';

    public function __construct(private ImportGraph $graph) {}

    /**
     * @param  list<string>  $changed  cesty od kořene repa
     * @param  array<string, string>  $lines  změněné řádky podle cesty od kořene repa ({@see ChangedLines})
     * @return list<string>|null testy od `apps/api`; null znamená celou sadu
     */
    public function for(array $changed, array $lines = []): ?array
    {
        $code = $folders = [];
        foreach ($changed as $path) {
            if (! str_starts_with($path, self::API)) {
                if (array_filter(self::ENVIRONMENT, fn (string $prefix) => str_starts_with($path, $prefix)) !== []) {
                    return null;
                }

                continue;
            }
            $relative = substr($path, strlen(self::API));
            $found = $this->affectedBy($relative, $lines[$path] ?? null);
            if ($found === null) {
                return null;
            }
            [$files, $folder] = $found;
            array_push($code, ...$files);
            if ($folder !== null) {
                $folders[$folder] = true;
            }
        }
        $reached = array_flip($this->graph->dependents(array_values(array_unique($code))));

        return array_values(array_filter(
            $this->graph->integrationTests(),
            fn (string $test) => isset($reached[$test]) || isset($folders[explode('/', $test)[2] ?? '']),
        ));
    }

    /**
     * Soubory, od kterých se hledají uživatelé, a složka testů, která běží celá; null znamená celou sadu.
     *
     * @return array{list<string>, string|null}|null
     */
    private function affectedBy(string $path, ?string $lines): ?array
    {
        if (str_starts_with($path, 'evals/')) {
            return [[], 'Evals'];
        }
        if ($path === self::BLIND_FAKE_EXCEPTIONS) {
            return $lines === null ? null : [self::testsNamedIn($lines), null];
        }
        if (in_array($path, self::TEST_FOUNDATION, true) || array_filter(self::APPLICATION_WIDE, fn (string $prefix) => str_starts_with($path, $prefix)) !== []) {
            return null;
        }
        if (preg_match(self::HTTP_LAYER, $path, $match) === 1) {
            return [[$path], $match[1]];
        }
        if (str_starts_with($path, 'app/') && str_ends_with($path, 'ServiceProvider.php')) {
            return $lines === null ? null : [$this->graph->namedIn($path, $lines), null];
        }
        if ((str_starts_with($path, 'app/') || str_starts_with($path, 'tests/')) && str_ends_with($path, '.php')) {
            return [[$path], null];
        }
        if (str_starts_with($path, 'app/')) {
            // Data vedle kódu, který je čte (pokyny režimu, šablony): uživatelé kódu ve stejné složce.
            return [$this->graph->phpIn(dirname($path)), null];
        }

        return null;
    }

    /** @return list<string> */
    private static function testsNamedIn(string $lines): array
    {
        preg_match_all('#tests/Integration/[\w/]+Test\.php#', $lines, $tests);

        return array_values(array_unique($tests[0]));
    }
}
