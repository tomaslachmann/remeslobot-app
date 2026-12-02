<?php

namespace Tests\Support\Ci\Changes\ServiceProvider;

use Tests\Support\Ci\ChangedLines;
use Tests\Support\Ci\Changes\ChangeRule;
use Tests\Support\Ci\ImportGraph;

/**
 * Service provider domény: graf přes něj obecně závislost nepřenáší ({@see ImportGraph}), změna se týká tříd
 * jmenovaných ve změněných řádcích. Změněný kód bez jména třídy (hodnota klíče tagu, argument v closure) nejde
 * přiřadit: celá sada; změna jen v komentářích nic. Provider celé aplikace (`app/Providers`) pustí celou sadu dřív.
 */
final class ServiceProviderChange implements ChangeRule
{
    public function covers(string $path): bool
    {
        return str_starts_with($path, self::API.'app/') && str_ends_with($path, 'ServiceProvider.php');
    }

    public function seeds(string $path, ?string $lines, ImportGraph $graph): ?array
    {
        if ($lines === null) {
            return null;
        }
        $code = ChangedLines::code($lines);
        $named = $graph->namedIn(substr($path, strlen(self::API)), $code);

        return $code !== '' && $named === [] ? null : $named;
    }
}
