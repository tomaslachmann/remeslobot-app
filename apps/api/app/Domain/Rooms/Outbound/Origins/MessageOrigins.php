<?php

namespace App\Domain\Rooms\Outbound\Origins;

use App\Domain\Rooms\InitiatedBy;
use App\Support\Registry\NamedRegistry;
use LogicException;

/**
 * Registr původů odchozí zprávy. Každá hodnota {@see InitiatedBy} (a CHECK v databázi) musí
 * mít modul; chybějící je chyba při sestavení registru, ne až u první zprávy.
 *
 * @extends NamedRegistry<MessageOrigin>
 */
final class MessageOrigins extends NamedRegistry
{
    /**
     * @param  iterable<mixed>  $origins
     */
    public function __construct(iterable $origins)
    {
        parent::__construct($origins);

        foreach (InitiatedBy::cases() as $case) {
            if ($this->find($case->value) === null) {
                throw new LogicException("Původ zprávy {$case->value} nemá modul.");
            }
        }
    }

    public function of(InitiatedBy $initiatedBy): MessageOrigin
    {
        return $this->get($initiatedBy->value);
    }

    /**
     * Původy, které se počítají do stropu zahajovaných zpráv.
     *
     * @return list<string>
     */
    public function limited(): array
    {
        return array_values(array_map(
            fn (MessageOrigin $origin) => $origin->name(),
            array_filter($this->all(), fn (MessageOrigin $origin) => $origin->countsTowardLimit()),
        ));
    }

    protected function kind(): string
    {
        return 'Původ zprávy';
    }

    protected function type(): string
    {
        return MessageOrigin::class;
    }
}
