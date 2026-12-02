<?php

namespace Tests\Support\Ci\Changes\Views;

use Tests\Support\Ci\Changes\ChangeRule;
use Tests\Support\Ci\ImportGraph;

/**
 * Šablona Blade: kód, který jmenuje pohled (`resources/views/portal/page.blade.php` → `portal.page`) nebo jiný pohled
 * z téže složky (`portal.…`; pohled vkládá dílčí šablony z vlastní složky). Když nic, celá sada.
 */
final class ViewChange implements ChangeRule
{
    private const string VIEWS = self::API.'resources/views/';

    public function covers(string $path): bool
    {
        return str_starts_with($path, self::VIEWS) && str_ends_with($path, '.blade.php');
    }

    public function seeds(string $path, ?string $lines, ImportGraph $graph): ?array
    {
        $view = str_replace('/', '.', substr($path, strlen(self::VIEWS), -strlen('.blade.php')));
        $folder = str_contains($view, '.') ? substr($view, 0, (int) strrpos($view, '.') + 1) : $view;
        $readers = $graph->withString(fn (string $string) => $string === $view || ($folder !== $view && str_starts_with($string, $folder) && ! str_contains($string, '/')));

        return $readers === [] ? null : $readers;
    }
}
