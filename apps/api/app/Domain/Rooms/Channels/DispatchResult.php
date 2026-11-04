<?php

namespace App\Domain\Rooms\Channels;

use App\Domain\Events\Schema\Field;
use App\Domain\Rooms\Outbound\OutboundStatus;
use LogicException;

/**
 * Výsledek odeslání nebo dohledání u poskytovatele: odesláno (s ID u poskytovatele), neodešlo,
 * nebo se neví (timeout, dohledání bez výsledku).
 */
final readonly class DispatchResult
{
    private function __construct(
        public OutboundStatus $status,
        public ?string $provider = null,
        public ?string $providerMessageId = null,
        /** Kód důvodu u neodeslané zprávy (od poskytovatele), tvar {@see Field::code()}. */
        public ?string $reason = null,
    ) {}

    public static function sent(?string $provider = null, ?string $providerMessageId = null): self
    {
        return new self(OutboundStatus::Sent, $provider, $providerMessageId);
    }

    /**
     * Důvod jde do `room_messages.status_reason` i do payloadu `room.message_status_changed`,
     * takže musí mít tvar kódu události ({@see Field::code()}). Jiný tvar je chyba adaptéru:
     * výjimka padne už tady (v testech adaptéru), ne až při zápisu výsledku v `RecordDispatch` (#396).
     *
     * @throws LogicException
     */
    public static function failed(string $reason): self
    {
        if (! Field::code()->accepts($reason)) {
            throw new LogicException("Důvod neodeslání „{$reason}“ není kód ve tvaru kódu události (Field::code).");
        }

        return new self(OutboundStatus::Failed, reason: $reason);
    }

    public static function unknown(): self
    {
        return new self(OutboundStatus::Unknown);
    }
}
