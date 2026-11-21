<?php

namespace App\Domain\Assistant\Context\Dossier\Observations;

use App\Domain\Assistant\Context\Dossier\Subjects\DossierSubject;
use App\Support\Registry\NamedRegistry;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;

/**
 * Registr postřehů složky (#1216): každý zdroj přispěje svou částí pod svým jménem, nejvýš `$limit` řádků. Celá
 * část má strop {@see self::MAX_CHARS} znaků, aby se složka firmy vešla do 6 000 tokenů (#263): nad strop se
 * zahazují nejstarší řádky napříč zdroji, nejnovější zůstanou. Odhad tokenů v repu není, proto strop ve znacích
 * zakódované části (s UUID a češtinou zhruba 2 000 tokenů).
 *
 * @phpstan-import-type Focus from DossierSubject
 * @phpstan-import-type Observation from ObservationSource
 *
 * @extends NamedRegistry<ObservationSource>
 */
final class Observations extends NamedRegistry
{
    public const int MAX_CHARS = 4500;

    /**
     * Postřehy subjektu po zdrojích; zdroj, který nic nemá, ve složce chybí.
     *
     * @param  Focus  $focus
     * @return array<string, list<Observation>>
     */
    public function of(array $focus, CarbonImmutable $since, Timezone $timezone, int $limit): array
    {
        $parts = [];
        foreach ($this->all() as $source) {
            $rows = $source->of($focus, $since, $timezone, $limit);
            if ($rows !== []) {
                $parts[$source->name()] = $rows;
            }
        }

        return self::capped($parts);
    }

    protected function kind(): string
    {
        return 'Zdroj postřehů';
    }

    protected function type(): string
    {
        return ObservationSource::class;
    }

    /**
     * Části bez nejstarších řádků, dokud zakódované nepřekročí strop; řádky každé části jsou od nejstaršího.
     *
     * @param  array<string, list<Observation>>  $parts
     * @return array<string, list<Observation>>
     */
    private static function capped(array $parts): array
    {
        while ($parts !== [] && mb_strlen(json_encode($parts, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) > self::MAX_CHARS) {
            $oldest = null;
            foreach ($parts as $name => $rows) {
                // Čas nese posun pásma (přes změnu času jiný), proto se porovnává okamžik, ne text.
                if ($oldest === null || CarbonImmutable::parse($rows[0]['at'])->lt(CarbonImmutable::parse($parts[$oldest][0]['at']))) {
                    $oldest = $name;
                }
            }
            array_shift($parts[$oldest]);
            if ($parts[$oldest] === []) {
                unset($parts[$oldest]);
            }
        }

        return $parts;
    }
}
