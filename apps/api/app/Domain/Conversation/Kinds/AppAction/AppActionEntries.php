<?php

namespace App\Domain\Conversation\Kinds\AppAction;

use App\Domain\Actions\Actor;
use App\Domain\Actions\ActorKind;
use App\Domain\Conversation\Actions\AppendEntry;
use App\Domain\Conversation\Conversation;
use App\Domain\Conversation\EntryIds;
use App\Domain\Events\Consumer;
use App\Domain\Events\EventTypes;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;
use App\Domain\Events\TellsConversation;

/**
 * Co řemeslník udělal přímo v aplikaci, dostane záznam v jeho rozhovoru (ADR 0049 zásada 10, #2196): jediná cesta pro
 * všechny přihlášené typy událostí ({@see TellsConversation}). Jen úkon, který udělal sám: schválená karta běží také za
 * něj, ale pod stropem verdiktu ({@see StoredEvent::$direct}), a o ní i o svých krocích Bára ví odjinud. Událost, o které
 * typ nic neříká, záznam nedostane.
 *
 * ID záznamu je odvozené z události, takže opakované zpracování druhý záznam nezaloží.
 */
final readonly class AppActionEntries implements Consumer
{
    public function __construct(private Conversation $conversation, private EventTypes $types) {}

    public function name(): string
    {
        return 'conversation.app_action_entries';
    }

    public function startsAt(): StartFrom
    {
        return StartFrom::Now;
    }

    public function handle(StoredEvent $event): void
    {
        if (! $event->direct || $event->actorKind !== ActorKind::Tradesman->value || $event->actorId === null) {
            return;
        }
        $type = $this->types->named($event->type);
        if (! $type instanceof TellsConversation || ($type->toldFacts([$event])[$event->id] ?? []) === []) {
            return;
        }

        $this->conversation->appendFromEvent(
            Actor::system($event->companyId),
            new AppendEntry(EntryIds::derived("app_action:{$event->id}"), $event->actorId, AppActionKind::NAME, [AppActionKind::EVENT_ID => $event->id]),
            ['event_id' => $event->id],
        );
    }
}
