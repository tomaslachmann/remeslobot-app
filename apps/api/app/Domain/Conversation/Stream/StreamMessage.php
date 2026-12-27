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
     * Text volání modelu, které skončilo voláním nástroje (#705). Model tenhle druh nezná: relé ho
     * pozná až podle konce volání, proto ve slovníku událostí modelu není.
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

    /**
     * Výmaz člověka smazal z rozhovoru obsah záznamů (#1569): aplikace načte rozhovor i výpis návrhů znovu, po kurzoru
     * `seq` se to nedozví. Zpráva záměrně nenese nic než druh: koho výmaz smazal ani kterých záznamů se týkal, aplikace
     * k novému načtení nepotřebuje.
     *
     * @return array{type: string}
     */
    public static function entriesErased(): array
    {
        return ['type' => 'entries_erased'];
    }

    /**
     * Karta `$proposalId` žádá řemeslníka o podpis (#1810): aplikace na popředí v rozhovoru mu hned nabídne Face ID nebo kód
     * pro tu kartu; žádost samu (kdo, kdy, jeho slova) a obsah karty čte z výpisu návrhů. Nese jen ID karty, žádné
     * osobní údaje (ADR 0040; ID nese i `entry_added` jako `seq`, rozhodnutí orchestrátora k #1810).
     *
     * @return array{type: string, proposal_id: string}
     */
    public static function signatureRequested(string $proposalId): array
    {
        return ['type' => 'signature_requested', 'proposal_id' => $proposalId];
    }
}
