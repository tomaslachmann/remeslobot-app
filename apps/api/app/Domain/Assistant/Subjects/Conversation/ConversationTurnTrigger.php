<?php

namespace App\Domain\Assistant\Subjects\Conversation;

use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Conversation\ConversationEntry;
use App\Domain\Conversation\EntryAuthor;
use App\Domain\Conversation\Events\EntryAdded;
use App\Domain\Conversation\Kinds\EntryKinds;
use App\Domain\Conversation\Kinds\SystemInput;
use App\Domain\Events\Consumer;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;
use App\Support\Tenancy\UserContext;

/**
 * Zpráva řemeslníka v rozhovoru spustí tah parťáka v režimu `tradesman` (#219): konzument logu
 * pošle job tahu nad rozhovorem uživatele. Co je zpráva řemeslníka, říká autor druhu záznamu,
 * ne jméno druhu; záznamy parťáka a systému tah nespouštějí, kromě výsledku karty, který je vstupem tahu
 * ({@see SystemInput}, ADR 0049 zásada 4). Job pro každou zprávu: tah vezme
 * všechny nezodpovězené, ostatní joby nic nenajdou.
 *
 * Job jde do fronty v transakci konzumenta, stejně jako u místnosti (fronta `database` je na
 * stejném spojení): kurzor i job se zapíšou spolu, nebo vůbec.
 */
final readonly class ConversationTurnTrigger implements Consumer
{
    public function __construct(private EntryKinds $kinds) {}

    public function name(): string
    {
        return 'assistant.conversation_turns';
    }

    public function startsAt(): StartFrom
    {
        return StartFrom::Now;
    }

    public function handle(StoredEvent $event): void
    {
        if (! $event->is(EntryAdded::class)) {
            return;
        }
        /** @var array{kind: string, user_id: string} $payload schéma typu události */
        $payload = $event->payload;

        if (in_array($payload['kind'], $this->kinds->writtenBy(EntryAuthor::Tradesman), true) || $this->startsTurn($payload, $event->aggregateId)) {
            dispatch(new RunAssistantTurn($event->companyId, ConversationTurnSubject::NAME, $payload['user_id'], AssistantMode::Tradesman));
        }
    }

    /**
     * Záznam od systému, který je vstupem tahu ({@see SystemInput}): výsledek karty, který to má v obsahu. Obsah v události
     * není (ADR 0040), čte se záznam v rozhovoru jeho vlastníka.
     *
     * @param  array{kind: string, user_id: string}  $payload
     */
    private function startsTurn(array $payload, string $entryId): bool
    {
        return in_array($payload['kind'], $this->kinds->systemInputs(), true)
            && UserContext::run($payload['user_id'], fn (): bool => ConversationEntry::query()->whereKey($entryId)->whereJsonContains('body', [SystemInput::STARTS_TURN => true])->exists());
    }
}
