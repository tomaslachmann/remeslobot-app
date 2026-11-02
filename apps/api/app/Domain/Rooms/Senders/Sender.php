<?php

namespace App\Domain\Rooms\Senders;

use App\Domain\People\Identifiers\Identifier;

/**
 * Výsledek {@see SenderIdentification::identify()}.
 */
final readonly class Sender
{
    private function __construct(
        public SenderKind $kind,
        public ?string $personId = null,
        public ?Identifier $identifier = null,
        public ?string $excludedBy = null,
    ) {}

    public static function known(string $personId): self
    {
        return new self(SenderKind::Known, personId: $personId);
    }

    public static function new(Identifier $identifier): self
    {
        return new self(SenderKind::New, identifier: $identifier);
    }

    public static function excluded(string $screen): self
    {
        return new self(SenderKind::Excluded, excludedBy: $screen);
    }

    public static function hidden(): self
    {
        return new self(SenderKind::Hidden);
    }
}
