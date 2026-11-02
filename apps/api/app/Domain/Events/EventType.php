<?php

namespace App\Domain\Events;

use App\Domain\Events\Schema\Field;

/**
 * Typ doménové události (ADR 0038, 0040). Každý typ je vlastní třída v podsložce `Events`
 * modulu, kterému patří, a modul ji registruje pod {@see EventsServiceProvider::TYPES}.
 * Akce ji zapíše přes `ActionContext::record()`.
 */
interface EventType
{
    /** Jméno v logu (`company.renamed`). Nemění se; jiný tvar payloadu zvedne verzi. */
    public function name(): string;

    public function version(): int;

    /** Druh agregátu, ke kterému událost patří (`company`). */
    public function aggregate(): string;

    /**
     * Schéma payloadu: přesně tato pole, bez osobních údajů (kontroluje {@see Schema\ForbiddenFields}).
     *
     * @return array<string, Field>
     */
    public function payload(): array;
}
