<?php

namespace Tests\Support\Ci;

/**
 * Mapa analýzy dopadu podle pokrytí (POC): které soubory aplikace každý test Integration při plném běhu skutečně
 * spustil. Vzniká z pokrytí částí ({@see self::fromCoverage()}), ukládá se jako JSON a na PR vybírá testy, které
 * změněný soubor opravdu prošly. Soubor, který v mapě není (nový, jen konstanty, rozhraní), vybírá dál graf.
 */
final readonly class CoverageMap
{
    /** @param  array<string, list<string>>  $tests  soubor aplikace => testy, které ho spustily (cesty od `apps/api`) */
    private function __construct(private array $tests) {}

    public static function load(string $file): self
    {
        /** @var array{files: array<string, list<string>>} $data */
        $data = json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);

        return new self($data['files']);
    }

    /**
     * Z pokrytí PHPUnitu po řádcích (soubor => řádek => id testů) mapa soubor => testy.
     *
     * @param  array<string, array<int, list<string>|null>>  $lineCoverage
     * @return array<string, list<string>>
     */
    public static function fromCoverage(array $lineCoverage, string $root): array
    {
        $files = [];
        foreach ($lineCoverage as $file => $lines) {
            $tests = [];
            foreach ($lines as $ids) {
                foreach ($ids ?? [] as $id) {
                    $tests[self::testFile($id)] = true;
                }
            }
            if ($tests !== []) {
                $files[substr($file, strlen($root) + 1)] = array_keys($tests);
            }
        }

        return $files;
    }

    /** Spustil soubor aplikace `$file` (od `apps/api`) při plném běhu aspoň jeden test? */
    public function knows(string $file): bool
    {
        return isset($this->tests[$file]);
    }

    /** @return list<string> testy, které soubor `$file` spustily */
    public function testsOf(string $file): array
    {
        return $this->tests[$file] ?? [];
    }

    /** Id testu Pestu (`P\Tests\Integration\X\YTest::…`) na soubor testu (`tests/Integration/X/YTest.php`). */
    private static function testFile(string $id): string
    {
        $class = explode('::', $id)[0];
        $class = str_starts_with($class, 'P\\') ? substr($class, 2) : $class;

        return lcfirst(str_replace('\\', '/', $class)).'.php';
    }
}
