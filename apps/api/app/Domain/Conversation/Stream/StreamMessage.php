<?php

namespace App\Domain\Conversation\Stream;

use App\Domain\Ai\Stream\Event;

/**
 * Zprávy streamu do aplikace řemeslníka (`packages/contracts/events/conversation.json`): jediné
 * místo, které je skládá.
 */
final class StreamMessage
{
    /**
     * Událost streamu odpovědi modelu v tahu `$turnId` (`text_delta`, `done`, `error` ze slovníku
     * událostí modelu). Text z `text_delta` je odpověď parťáka: platí, dokud nepřijde `error`, a
     * celá odpověď pak přijde jako záznam rozhovoru.
     *
     * @return array{type: string, turn_id: string, event: array<string, string|int>}
     */
    public static function turnEvent(string $turnId, Event $event): array
    {
        return ['type' => 'turn_event', 'turn_id' => $turnId, 'event' => $event->payload()];
    }

    /**
     * Text, který parťák napsal před voláním nástroje (#705). Model tenhle druh nezná: relé ho pozná
     * až podle volání nástroje po textu, proto ve slovníku událostí modelu není.
     *
     * @return array{type: string, turn_id: string, event: array{type: string, text: string}}
     */
    public static function thinkingDelta(string $turnId, string $text): array
    {
        return ['type' => 'turn_event', 'turn_id' => $turnId, 'event' => ['type' => 'thinking_delta', 'text' => $text]];
    }

    /**
     * Do rozhovoru přibyl záznam s pořadím `$seq`: aplikace si ho dočte po kurzoru `seq`.
     *
     * @return array{type: string, seq: int}
     */
    public static function entryAdded(int $seq): array
    {
        return ['type' => 'entry_added', 'seq' => $seq];
    }

    /**
     * Vznikl návrh mimo rozhovor: aplikace si obnoví výpis návrhů (`GET …/proposals`). Zpráva
     * záměrně nenese nic než druh, data jdou jen z výpisu.
     *
     * @return array{type: string}
     */
    public static function proposalRaised(): array
    {
        return ['type' => 'proposal_raised'];
    }
}
