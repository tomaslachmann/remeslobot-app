<?php

namespace App\Domain\Conversation\Kinds\AppAction;

use App\Domain\Actions\PayloadFields;
use App\Domain\Conversation\ConversationEntry;
use App\Domain\Conversation\EntryAuthor;
use App\Domain\Conversation\Kinds\Aside;
use App\Domain\Conversation\Kinds\AsideGroup;
use App\Domain\Conversation\Kinds\EntryContent;
use App\Domain\Conversation\Kinds\EntryFacts;
use App\Domain\Conversation\Kinds\EntryView;
use App\Domain\Conversation\Kinds\NotAThing;
use App\Domain\Events\EventLog;
use App\Domain\Events\EventTypes;
use App\Domain\Events\StoredEvent;
use App\Domain\Events\TellsConversation;
use Throwable;

/**
 * Úkon řemeslníka přímo v aplikaci, mimo kartu, jako záznam od systému (ADR 0049 zásada 10, #2196): obsah je jen
 * `event_id`. Co udělal, říká při čtení typ události ({@see TellsConversation}), takže se do záznamu nic nekopíruje.
 * Bára o něm ví v dalším tahu. Vstupem tahu není a tah nespouští; za slova řemeslníka neplatí (zásada 5). Aplikace
 * ho neukazuje.
 */
final readonly class AppActionKind implements Aside, EntryFacts, NotAThing
{
    public const string NAME = 'app_action';

    /** Pole obsahu: událost, kterou úkon zapsal. */
    public const string EVENT_ID = 'event_id';

    /** Klíč faktů pro model: sám říká, kdo to udělal a kde. */
    public const string FACTS = 'tradesman_in_app';

    public function __construct(private EventLog $log, private EventTypes $types) {}

    public function group(): AsideGroup
    {
        return AsideGroup::AppActions;
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function author(): EntryAuthor
    {
        return EntryAuthor::Assistant;
    }

    public function validate(EntryContent $content): void
    {
        $content->assertRefs([]);
        PayloadFields::only($content->body, [self::EVENT_ID], [], EntryContent::INVALID);
        PayloadFields::id($content->body, self::EVENT_ID, EntryContent::INVALID);
    }

    public function view(ConversationEntry $entry): EntryView
    {
        return new EntryView;
    }

    /** Záznam bez faktů (událost v logu není, typ už není přihlášený nebo nic neříká) chybí. */
    public function facts(array $entries): array
    {
        $eventIds = [];
        foreach ($entries as $entry) {
            $eventId = $entry->body[self::EVENT_ID] ?? null;
            if (is_string($eventId)) {
                $eventIds[$entry->id] = $eventId;
            }
        }
        $told = $this->told($this->log->findByIds(array_values($eventIds)));

        $facts = [];
        foreach ($eventIds as $entryId => $eventId) {
            if (($told[$eventId] ?? []) !== []) {
                $facts[$entryId] = [self::FACTS => $told[$eventId]];
            }
        }

        return $facts;
    }

    /**
     * Fakta událostí, každý typ jednou pro všechny své. Typ, který proti kontraktu vyhodí výjimku, se nahlásí a jeho fakta
     * chybí: historie se skládá v každém tahu člena a jeden vadný typ je nesmí shodit.
     *
     * @param  array<string, StoredEvent>  $events
     * @return array<string, array<string, mixed>> podle ID události
     */
    private function told(array $events): array
    {
        $byType = [];
        foreach ($events as $event) {
            $byType[$event->type][] = $event;
        }

        $told = [];
        foreach ($byType as $name => $ofType) {
            $type = $this->types->named($name);
            if (! $type instanceof TellsConversation) {
                continue;
            }
            try {
                $told += $type->toldFacts($ofType);
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $told;
    }
}
