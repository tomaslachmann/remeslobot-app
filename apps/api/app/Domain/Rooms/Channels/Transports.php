<?php

namespace App\Domain\Rooms\Channels;

use App\Domain\Rooms\RoomsServiceProvider;
use App\Support\Registry\NamedRegistry;
use LogicException;

/**
 * Registr odeslání podle jména kanálu (pod {@see RoomsServiceProvider::TRANSPORTS}). Odeslání
 * kanálu, který není registrovaný, je chyba sestavení registru.
 *
 * @extends NamedRegistry<Transport>
 */
final class Transports extends NamedRegistry
{
    /**
     * @param  iterable<mixed>  $transports
     */
    public function __construct(iterable $transports, Channels $channels)
    {
        parent::__construct($transports);

        foreach ($this->names() as $name) {
            if ($channels->find($name) === null) {
                throw new LogicException("Odeslání {$name} nepatří žádnému kanálu.");
            }
        }
    }

    protected function kind(): string
    {
        return 'Odeslání';
    }

    protected function type(): string
    {
        return Transport::class;
    }
}
