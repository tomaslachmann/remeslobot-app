<?php

namespace Tests\Support\Ci\Changes\PhpCode;

use Tests\Support\Ci\Changes\ChangeRule;
use Tests\Support\Ci\CoverageMap;
use Tests\Support\Ci\ImportGraph;

/**
 * Kód aplikace nebo testů: jeho uživatelé podle grafu odkazů (změněný test pustí sám sebe). S mapou pokrytí
 * (POC) soubor aplikace, který plný běh spustil, vybere jen testy, které ho opravdu prošly.
 */
final readonly class PhpCodeChange implements ChangeRule
{
    public function __construct(private ?CoverageMap $coverage = null) {}

    public function covers(string $path): bool
    {
        return (str_starts_with($path, self::API.'app/') || str_starts_with($path, self::API.'tests/')) && str_ends_with($path, '.php');
    }

    public function seeds(string $path, ?string $lines, ImportGraph $graph): array
    {
        $relative = substr($path, strlen(self::API));

        return $this->coverage?->knows($relative) ? $this->coverage->testsOf($relative) : [$relative];
    }
}
