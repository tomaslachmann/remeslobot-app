<?php

namespace App\Domain\Assistant\Modes\Tradesman\Summaries;

use App\Domain\Conversation\Events\EntryAdded;
use App\Domain\Conversation\Kinds\EntryKinds;
use App\Domain\Conversation\Summaries\ConversationSummary;
use App\Domain\Events\Consumer;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;
use App\Support\Tenancy\UserContext;

/**
 * Když od posledního shrnutí přibylo dost řeči (#807, „dle zaplnění“; kroky stranou se nepočítají,
 * #291), požádá z logu událostí o nové. Časovač žádný: bez nových záznamů se nic neděje. Job počká {@see self::DELAY} sekund,
 * aby běžel, až se tah dokončí a řemeslník nic nečeká: nikdo na něj nespoléhá, záznamy mezitím
 * zůstávají v historii celé.
 */
final readonly class ConversationSummaryTrigger implements Consumer
{
    /** Za kolik sekund se shrnutí složí (moje rozhodnutí, #807). */
    public const int DELAY = 300;

    public function __construct(private ConversationSummaryComposer $composer, private EntryKinds $kinds) {}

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
        /** @var array{user_id: string, kind: string} $payload schéma typu události */
        $payload = $event->payload;
        // Krok stranou řeči shrnutí nespouští (#291).
        if (in_array($payload['kind'], $this->kinds->asides(), true)) {
            return;
        }

        if (UserContext::run($payload['user_id'], fn (): bool => $this->composer->due(ConversationSummary::current()?->to_seq))) {
            ComposeConversationSummary::request($event->companyId, $payload['user_id'], self::DELAY);
        }
    }
}
