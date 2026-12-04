<?php

namespace App\Domain\Rooms\Outbound\Receipts;

use App\Domain\Events\Schema\Field;
use App\Domain\Rooms\Outbound\OutboundStatus;
use LogicException;

/**
 * Doručenka poskytovatele k pokusu odchozí zprávy (#1034): kanál, reference pokusu, kterou poskytovatel
 * dostal při odeslání, stav, na který zprávu posouvá, a ID zprávy u poskytovatele. Stav převádí na
 * {@see OutboundStatus} adaptér poskytovatele; zapisuje ji {@see DeliveryReceipts}.
 */
final readonly class DeliveryReceipt
{
    /**
     * @throws LogicException důvod nemá tvar kódu události ({@see Field::code()}): chyba adaptéru, jako u `DispatchResult::failed`
     */
    public function __construct(
        public string $channel,
        public string $reference,
        public OutboundStatus $status,
        public string $provider,
        public string $providerMessageId,
        /** Kód důvodu u nedoručené zprávy (`failed`), tvar {@see Field::code()}; jinak `null`. */
        public ?string $reason = null,
    ) {
        if ($reason !== null && ! Field::code()->accepts($reason)) {
            throw new LogicException("Důvod nedoručení „{$reason}“ není kód ve tvaru kódu události (Field::code).");
        }
    }
}
