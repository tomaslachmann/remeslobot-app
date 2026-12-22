<?php

namespace App\Domain\Events;

/**
 * Kdo a kterým příkazem událost způsobil: firma a aktér příkazu a jeho záznam
 * v `action_invocations` (ADR 0038). Sestavuje ho `ActionContext`.
 */
final readonly class EventCause
{
    public function __construct(
        public string $companyId,
        public string $actorKind,
        public ?string $actorId,
        public string $invocationId,
        /** Jednal aktér bez stropu verdiktu, tedy sám, ne příkazem schválené karty ani nástrojem (#2196)? */
        public bool $direct = false,
    ) {}
}
