<?php

namespace App\Domain\Rooms\Channels;

use App\Domain\People\Identifiers\IdentifierTypes;
use App\Domain\Rooms\RoomsServiceProvider;
use App\Support\Registry\NamedRegistry;
use LogicException;

/**
 * Registr kanálů (pod {@see RoomsServiceProvider::CHANNELS}). Sestaví se jednou za proces;
 * dva kanály se stejným jménem, kanál s neznámým druhem identifikátoru nebo kanál, který
 * odpovídá neznámým kanálem, jsou chyba.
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

        foreach ($this->all() as $channel) {
            if ($this->find($channel->replyVia()) === null) {
                throw new LogicException("Kanál {$channel->name()} odpovídá neznámým kanálem {$channel->replyVia()}.");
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
