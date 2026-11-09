<?php

namespace App\Domain\Assistant\Modes\Tradesman\Summaries;

use App\Domain\Conversation\Events\EntryAdded;
use App\Domain\Conversation\Summaries\ConversationSummary;
use App\Domain\Events\Consumer;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;
use App\Support\Tenancy\UserContext;

/**
 * Když od posledního shrnutí přibylo dost záznamů (#807, „dle zaplnění“), požádá z logu událostí
 * o nové. Časovač žádný: bez nových záznamů se nic neděje. Job počká {@see self::DELAY} sekund,
 * aby běžel, až se tah dokončí a řemeslník nic nečeká: nikdo na něj nespoléhá, záznamy mezitím
 * zůstávají v historii celé.
 */
final readonly class ConversationSummaryTrigger implements Consumer
{
    /** Za kolik sekund se shrnutí složí (moje rozhodnutí, #807). */
    public const int DELAY = 300;

    public function name(): string
    {
        return 'assistant.conversation_summaries';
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
        /** @var array{user_id: string, seq: int} $payload schéma typu události */
        $payload = $event->payload;
        $coveredThrough = UserContext::run($payload['user_id'], fn (): ?int => ConversationSummary::current()?->to_seq);

        if (ConversationSummaryComposer::due($payload['seq'], $coveredThrough)) {
            ComposeConversationSummary::request($event->companyId, $payload['user_id'], self::DELAY);
        }
    }
}
