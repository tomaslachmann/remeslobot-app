<?php

namespace App\Domain\Sms;

/**
 * Výsledek odeslání SMS: přijato poskytovatelem (s jeho ID), odmítnuto (kód důvodu, znovu neposílat),
 * nebo se neví (timeout, výpadek spojení, přetížení poskytovatele). SMS se nikdy neposílá znovu
 * naslepo (ADR 0038): „neví se“ řeší volající, u zprávy místnosti dohledáním a otázkou řemeslníkovi (#36).
 */
final readonly class SmsResult
{
    private function __construct(
        public ?string $provider = null,
        /** ID zprávy u poskytovatele; vyplněné právě u přijaté zprávy. */
        public ?string $providerMessageId = null,
        /** Kód důvodu odmítnutí ve tvaru `Field::code()`; vyplněný právě u odmítnuté zprávy. */
        public ?string $reason = null,
    ) {}

    public static function accepted(string $provider, string $providerMessageId): self
    {
        return new self($provider, $providerMessageId);
    }

    public static function rejected(string $reason): self
    {
        return new self(reason: $reason);
    }

    public static function unknown(): self
    {
        return new self;
    }
}
