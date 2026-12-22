<?php

namespace App\Domain\Costs\Events;

use App\Domain\Events\Schema\Field;
use App\Domain\Events\StoredEvent;
use App\Domain\Events\TellsConversation;

/** Odpojení omylem doložené fotky od nákladu z věty; nese částku před odpojením i po něm (vrácená oprava). */
final class CostReceiptDetached implements TellsConversation
{
    public function name(): string
    {
        return 'cost.receipt_detached';
    }

    public function version(): int
    {
        return 1;
    }

    public function aggregate(): string
    {
        return 'cost';
    }

    public function payload(): array
    {
        return [
            'file_id' => Field::id(),
            'previous_total' => Field::integer(),
            'previous_currency' => Field::code(),
            'total' => Field::integer(),
            'currency' => Field::code(),
        ];
    }

    public function toldFacts(array $events): array
    {
        return array_column(array_map(fn (StoredEvent $event) => [$event->id, ['action' => 'cost_receipt_detached', 'cost_id' => $event->aggregateId, 'file_id' => $event->payload['file_id']]], $events), 1, 0);
    }
}
