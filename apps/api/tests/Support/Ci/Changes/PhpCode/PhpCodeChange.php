<?php

namespace Tests\Support\Ci\Changes\PhpCode;

use Tests\Support\Ci\Changes\ChangeRule;
use Tests\Support\Ci\ImportGraph;

/**
 * Kód aplikace nebo testů: jeho uživatelé podle grafu odkazů (změněný test pustí sám sebe). Celou sadu spustí třída,
 * kterou provider jmenuje, ale registrace jí uživatele nedala (posluchač, plánovaná úloha; {@see ImportGraph::isUnwired()}):
 * kdo ji volá, graf neví. A kód, který používá základ všech testů (migrace, `bootstrap/app.php`; {@see ImportGraph::isBase()}).
 */
final class PhpCodeChange implements ChangeRule
{
    public function covers(string $path): bool
    {
        return (str_starts_with($path, self::API.'app/') || str_starts_with($path, self::API.'tests/')) && str_ends_with($path, '.php');
    }

    public function seeds(string $path, ?string $lines, ImportGraph $graph): ?array
    {
        $relative = substr($path, strlen(self::API));

        return $graph->isUnwired($relative) || $graph->isBase($relative) ? null : [$relative];
    }
}
