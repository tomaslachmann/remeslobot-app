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

    /** @return list<string> zákazníci, za které `$personId` píše, ze všech modulů ({@see InboundRoute::customersOf()}) */
    public function customersOf(string $personId): array
    {
        return array_values(array_unique(array_merge(...array_values(array_map(fn (InboundRoute $route) => $route->customersOf($personId), $this->all())))));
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
