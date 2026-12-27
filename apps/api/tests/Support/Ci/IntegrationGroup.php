<?php

namespace Tests\Support\Ci;

use InvalidArgumentException;
use Symfony\Component\Finder\Finder;

/**
 * Skupina testových souborů Integration pro jeden runner v nočním a ručním běhu (#2555). Skupiny
 * se nepřekrývají a dohromady dají celou sadu. Soubory se rozdávají po jednom podle abecedy, takže
 * se pomalá složka rozloží do všech skupin.
 */
final class IntegrationGroup
{
    /**
     * @param  string  $group  pořadí a počet skupin, třeba `2/8`
     * @return list<string> cesty od `$root`
     */
    public static function files(string $root, string $group): array
    {
        if (preg_match('~^([1-9]\d*)/([1-9]\d*)$~', $group, $match) !== 1 || (int) $match[1] > (int) $match[2]) {
            throw new InvalidArgumentException("Skupina Integration má tvar pořadí/počet, ne „{$group}“.");
        }
        $files = [];
        foreach (Finder::create()->files()->in("{$root}/tests/Integration")->name('*Test.php')->sortByName() as $file) {
            $files[] = "tests/Integration/{$file->getRelativePathname()}";
        }

        return array_values(array_filter($files, fn (int $index) => $index % (int) $match[2] === (int) $match[1] - 1, ARRAY_FILTER_USE_KEY));
    }
}
