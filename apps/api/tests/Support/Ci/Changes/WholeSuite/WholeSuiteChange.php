<?php

namespace Tests\Support\Ci\Changes\WholeSuite;

use Tests\Support\Ci\Changes\ChangeRule;
use Tests\Support\Ci\ImportGraph;

/**
 * Změna prostředí nebo základu, který platí pro všechny testy a na který se neodkazuje jménem: celá sada.
 * Composer: nová verze balíčku může změnit cokoli, co ho používá, i přes framework.
 */
final class WholeSuiteChange implements ChangeRule
{
    private const array PREFIXES = [
        '.github/', 'docker/', 'docker-compose.yml',
        self::API.'bootstrap/', self::API.'app/Providers/', self::API.'app/Http/Middleware/',
    ];

    private const array FILES = [
        self::API.'tests/Pest.php', self::API.'tests/TestCase.php', self::API.'phpunit.xml', self::API.'composer.json',
        self::API.'composer.lock', self::API.'Dockerfile', self::API.'.env.example',
    ];

    public function covers(string $path): bool
    {
        return in_array($path, self::FILES, true) || array_any(self::PREFIXES, fn (string $prefix) => str_starts_with($path, $prefix));
    }

    public function seeds(string $path, ?string $lines, ImportGraph $graph): ?array
    {
        return null;
    }
}
