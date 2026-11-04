<?php

namespace App\Domain\Evals\Kinds\Turn\World\Subjects\Conversation;

use App\Domain\Assistant\Subjects\Conversation\ConversationTurnSubject;
use App\Domain\Conversation\ConversationEntry;
use App\Domain\Conversation\Kinds\EntryKinds;
use App\Domain\Evals\Kinds\Turn\World\Subjects\WorldSubject;
use App\Domain\Evals\Kinds\Turn\World\TurnWorld;
use App\Support\Tenancy\UserContext;

/**
 * Rozhovor řemeslníka s parťákem v aplikaci (#219), který začal seed `fixtures.tradesman_messages`.
 * Přepis jsou záznamy rozhovoru tak, jak je vidí aplikace: kdo psal (`tradesman`, `assistant`),
 * kanál `app` a text, blok jako JSON (druh a sloty), odkaz bez textu jako jeho druh.
 */
final readonly class ConversationWorldSubject implements WorldSubject
{
    /** Kanál záznamů rozhovoru v přepisu. */
    public const string CHANNEL = 'app';

    public function __construct(private string $userId) {}

    public function type(): string
    {
        return ConversationTurnSubject::NAME;
    }

    public function id(): string
    {
        return $this->userId;
    }

    public function transcript(TurnWorld $world): array
    {
        $kinds = app(EntryKinds::class);
        $entries = UserContext::run($this->userId, fn (): array => $world->read(fn (): array => ConversationEntry::query()->orderBy('seq')->get()->all()));

        return array_values(array_map(fn (ConversationEntry $entry) => self::line($kinds, $entry), $entries));
    }

    /** @return array{from: string, channel: string, body: string} */
    private static function line(EntryKinds $kinds, ConversationEntry $entry): array
    {
        $kind = $kinds->stored($entry->kind);
        $view = $kind->view($entry);
        $block = $view->block === null ? null : json_encode(['type' => $view->block->type, 'slots' => $view->block->slots], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

        return ['from' => $kind->author()->value, 'channel' => self::CHANNEL, 'body' => $view->text ?? $block ?? $entry->kind];
    }
}
