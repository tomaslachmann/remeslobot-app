<?php

namespace Tests\Support\Ci\Changes\ServiceProvider;

use Tests\Support\Ci\Changes\ChangeRule;
use Tests\Support\Ci\ImportGraph;

/**
 * Service provider domény: graf přes něj závislost nepřenáší ({@see ImportGraph}), změna se týká tříd jmenovaných
 * ve změněných řádcích. Provider celé aplikace (`app/Providers`) pustí celou sadu dřív.
 */
final class ServiceProviderChange implements ChangeRule
{
    public function covers(string $path): bool
    {
        return str_starts_with($path, self::API.'app/') && str_ends_with($path, 'ServiceProvider.php');
    }

    public function seeds(string $path, ?string $lines, ImportGraph $graph): ?array
    {
        return $lines === null ? null : $graph->namedIn(substr($path, strlen(self::API)), $lines);
    }
}
