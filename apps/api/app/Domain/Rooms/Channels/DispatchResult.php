<?php

namespace App\Domain\Rooms\Channels;

use App\Domain\Rooms\Outbound\OutboundStatus;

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
        /** Kód důvodu u neodeslané zprávy (od poskytovatele). */
        public ?string $reason = null,
    ) {}

    public static function sent(?string $provider = null, ?string $providerMessageId = null): self
    {
        return new self(OutboundStatus::Sent, $provider, $providerMessageId);
    }

    public static function failed(string $reason): self
    {
        return new self(OutboundStatus::Failed, reason: $reason);
    }

    public static function unknown(): self
    {
        return new self(OutboundStatus::Unknown);
    }
}
