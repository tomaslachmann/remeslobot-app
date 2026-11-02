<?php

namespace App\Domain\Rooms\Channels;

use App\Domain\People\Identifiers\IdentifierTypes;
use App\Domain\Rooms\RoomsServiceProvider;
use App\Support\Registry\UniqueNames;
use LogicException;

/**
 * Registr kanálů (pod {@see RoomsServiceProvider::CHANNELS}). Sestaví se jednou za proces;
 * dva kanály se stejným jménem nebo kanál s neznámým druhem identifikátoru jsou chyba.
 */
final class Channels
{
    /** @var array<string, Channel> */
    private array $channels;

    /**
     * @param  iterable<Channel>  $channels
     */
    public function __construct(iterable $channels, IdentifierTypes $identifierTypes)
    {
        $this->channels = UniqueNames::index($channels, fn (Channel $channel) => $channel->name(), 'Kanál');

        foreach ($this->channels as $channel) {
            $type = $channel->senderIdentifierType();

            if ($type !== null && ! in_array($type, $identifierTypes->names(), true)) {
                throw new LogicException("Kanál {$channel->name()} označuje odesílatele neznámým druhem identifikátoru {$type}.");
            }
        }
    }

    public function find(string $name): ?Channel
    {
        return $this->channels[$name] ?? null;
    }

    /**
     * @return list<string>
     */
    public function names(): array
    {
        return array_keys($this->channels);
    }
}
