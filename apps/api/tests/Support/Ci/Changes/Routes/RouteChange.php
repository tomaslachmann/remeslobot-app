<?php

namespace Tests\Support\Ci\Changes\Routes;

use Tests\Support\Ci\ChangedLines;
use Tests\Support\Ci\Changes\ChangeRule;
use Tests\Support\Ci\ImportGraph;
use Tests\Support\Ci\RouteUsage;

/**
 * Routy: kontrolery jmenované ve změněných řádcích a testy, které volají adresy z těch řádků ({@see RouteUsage}).
 * Změněný řádek bez adresy i kontroleru (skupina, middleware) nejde přiřadit: celá sada.
 */
final class RouteChange implements ChangeRule
{
    public function covers(string $path): bool
    {
        return str_starts_with($path, self::API.'routes/') && str_ends_with($path, '.php');
    }

    public function seeds(string $path, ?string $lines, ImportGraph $graph): ?array
    {
        if ($lines === null) {
            return null;
        }
        $code = ChangedLines::code($lines);
        if ($code === '') {
            return [];
        }
        $controllers = $graph->namedIn(substr($path, strlen(self::API)), $code);
        $segments = RouteUsage::segmentsIn($code);
        $calling = array_intersect($graph->integrationTests(), $graph->withString(fn (string $string) => array_any($segments, fn (string $segment) => RouteUsage::hits($string, $segment))));
        $seeds = array_values(array_unique([...$controllers, ...$calling]));

        return $seeds === [] ? null : $seeds;
    }
}
