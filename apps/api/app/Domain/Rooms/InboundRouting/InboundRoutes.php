<?php

namespace App\Domain\Rooms\InboundRouting;

use App\Domain\Rooms\RoomsServiceProvider;
use App\Support\Registry\NamedRegistry;

/**
 * Registr modulů {@see InboundRoute} (pod {@see RoomsServiceProvider::INBOUND_ROUTES}).
 *
 * @extends NamedRegistry<InboundRoute>
 */
final class InboundRoutes extends NamedRegistry
{
    /**
     * Čí je místnost pro zprávu odesílatele, když se na ní moduly shodnou. Bez směrování, i když každý modul ukáže na
     * jiného člověka, `null`: zpráva jde do vlastní místnosti odesílatele, nikdy do cizí naslepo.
     */
    public function roomPersonId(string $authorPersonId): ?string
    {
        $people = array_values(array_unique(array_filter(
            array_map(fn (InboundRoute $route) => $route->roomPersonId($authorPersonId), $this->all()),
            is_string(...),
        )));

        return count($people) === 1 ? $people[0] : null;
    }

    /**
     * Zakázky, mezi kterými má pro zprávu odesílatele vybrat řemeslník ({@see InboundRoute::jobsToAsk()}); prázdné, když
     * místnost určí některý modul, i když se na ní moduly neshodnou: otázka na zakázky jednoho z nich by to nerozhodla.
     *
     * @return list<string>
     */
    public function jobsToAsk(string $authorPersonId): array
    {
        foreach ($this->all() as $route) {
            if ($route->roomPersonId($authorPersonId) !== null) {
                return [];
            }
        }

        return array_values(array_unique(array_merge(...array_map(fn (InboundRoute $route) => $route->jobsToAsk($authorPersonId), $this->all()))));
    }

    /** @return list<string> zákazníci, za které `$personId` píše, ze všech modulů ({@see InboundRoute::customersOf()}) */
    public function customersOf(string $personId): array
    {
        return array_values(array_unique(array_merge(...array_map(fn (InboundRoute $route) => $route->customersOf($personId), $this->all()))));
    }

    protected function kind(): string
    {
        return 'Směrování příchozí zprávy';
    }

    protected function type(): string
    {
        return InboundRoute::class;
    }
}
