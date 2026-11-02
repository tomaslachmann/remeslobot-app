<?php

namespace App\Domain\Rooms\Channels;

use App\Domain\People\Identifiers\IdentifierTypes;
use App\Domain\Rooms\RoomsServiceProvider;
use App\Support\Registry\NamedRegistry;
use LogicException;

/**
 * Registr kanálů (pod {@see RoomsServiceProvider::CHANNELS}). Sestaví se jednou za proces;
 * dva kanály se stejným jménem nebo kanál s neznámým druhem identifikátoru jsou chyba.
 *
 * @extends NamedRegistry<Channel>
 */
final class Channels extends NamedRegistry
{
    /**
     * @param  iterable<mixed>  $channels
     */
    public function __construct(iterable $channels, IdentifierTypes $identifierTypes)
    {
        parent::__construct($channels);

        foreach ($this->all() as $channel) {
            $type = $channel->senderIdentifierType();

            if ($type !== null && ! in_array($type, $identifierTypes->names(), true)) {
                throw new LogicException("Kanál {$channel->name()} označuje odesílatele neznámým druhem identifikátoru {$type}.");
            }
        }
    }

    protected function kind(): string
    {
        return 'Kanál';
    }

    protected function type(): string
    {
        return Channel::class;
    }
}
