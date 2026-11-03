<?php

namespace App\Domain\Conversation;

use App\Domain\Actions\Actor;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\Rejection;

/**
 * Kdo záznam rozhovoru píše (druh záznamu to určuje). Řemeslník píše jen do vlastního rozhovoru
 * a jen sám za sebe (zakladatel, #212: zpráva parťákovi je vlastní akce řemeslníka). Parťák píše
 * jen jako parťák vlastníka rozhovoru (`Actor::assistantFor`), systém (souhrn dne, výsledek
 * návrhu) do rozhovoru kteréhokoli člena. Zákazník ani parťák na jeho straně do rozhovoru
 * řemeslníka nepíšou nikdy (k tomu i třída rizika `CustomerNever` na zápisu).
 */
enum EntryAuthor: string
{
    case Tradesman = 'tradesman';
    case Assistant = 'assistant';

    /** @throws Rejection aktér záznam tohoto autora do rozhovoru `$userId` psát nesmí */
    public function assertWrittenBy(Actor $actor, string $userId): void
    {
        $allowed = match ($this) {
            self::Tradesman => $actor->kind === ActorKind::Tradesman && self::same($actor->id, $userId),
            self::Assistant => ($actor->assistsUser() && self::same($actor->id, $userId)) || $actor->kind === ActorKind::System,
        };

        if (! $allowed) {
            throw new Rejection('entry_author_not_allowed', 'Tenhle záznam do rozhovoru tento aktér psát nesmí.');
        }
    }

    private static function same(?string $actorId, string $userId): bool
    {
        return $actorId !== null && strtolower($actorId) === strtolower($userId);
    }
}
