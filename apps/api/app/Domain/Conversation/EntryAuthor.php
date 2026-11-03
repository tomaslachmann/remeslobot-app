<?php

namespace App\Domain\Conversation;

use App\Domain\Actions\Actor;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\Rejection;

/**
 * Kdo záznam rozhovoru píše (druh záznamu to určuje). Řemeslník píše jen do vlastního rozhovoru
 * a jen sám za sebe (zakladatel, #212: zpráva parťákovi je vlastní akce řemeslníka). Parťák
 * a systém (souhrn dne, výsledek návrhu) píšou do rozhovoru kteréhokoli člena firmy. Zákazník
 * (odkaz z portálu) nepíše do rozhovoru řemeslníka nikdy.
 */
enum EntryAuthor: string
{
    case Tradesman = 'tradesman';
    case Assistant = 'assistant';

    /** @throws Rejection aktér záznam tohoto autora do rozhovoru `$userId` psát nesmí */
    public function assertWrittenBy(Actor $actor, string $userId): void
    {
        $allowed = match ($this) {
            self::Tradesman => $actor->kind === ActorKind::Tradesman && strtolower((string) $actor->id) === strtolower($userId),
            self::Assistant => in_array($actor->kind, [ActorKind::Assistant, ActorKind::System], true),
        };

        if (! $allowed) {
            throw new Rejection('entry_author_not_allowed', 'Tenhle záznam do rozhovoru tento aktér psát nesmí.');
        }
    }
}
