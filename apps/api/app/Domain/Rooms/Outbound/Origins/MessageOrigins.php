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
        return $this->namesWhere(fn (MessageOrigin $origin) => $origin->countsTowardLimit());
    }

    /**
     * Původy, které kryjí starší zprávy zákazníka ({@see MessageOrigin::answersCustomer()}).
     *
     * @return list<string>
     */
    public function answering(): array
    {
        return $this->namesWhere(fn (MessageOrigin $origin) => $origin->answersCustomer());
    }

    /**
     * Původy zpráv, které jsou textem řemeslníka ({@see MessageOrigin::writtenByTradesman()}).
     *
     * @return list<string>
     */
    public function tradesmanWritten(): array
    {
        return $this->namesWhere(fn (MessageOrigin $origin) => $origin->writtenByTradesman());
    }

    /**
     * Původy, které drží tiché hodiny i při převzetí ({@see MessageOrigin::heldByQuietHours()}).
     *
     * @return list<string>
     */
    public function quiet(): array
    {
        return $this->namesWhere(fn (MessageOrigin $origin) => $origin->heldByQuietHours());
    }

    /**
     * @param  callable(MessageOrigin): bool  $filter
     * @return list<string>
     */
    private function namesWhere(callable $filter): array
    {
        return array_values(array_map(fn (MessageOrigin $origin) => $origin->name(), array_filter($this->all(), $filter)));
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
