<?php

namespace App\Domain\Assistant\Subjects\Conversation;

use App\Domain\Conversation\ConversationEntry;
use App\Domain\Conversation\EntryAuthor;
use App\Domain\Conversation\Kinds\EntryKinds;
use App\Domain\Conversation\Kinds\TextAssistant\QuickReplies;
use App\Domain\Conversation\Kinds\TextAssistant\TextAssistantKind;

/**
 * Jediná definice, na jakou otázku Báry řemeslníkův záznam rozhovoru odpovídá, aby „Ano.“ něco znamenalo (#2064,
 * zakladatel 20. 12. 2026: „Ano, i její poslední otázku (Doporučeno)“): u odpovědi na kartu znění karty
 * ({@see CardAnswers::answers()}, `in_reply_to.question`), jinak poslední zpráva Báry před jeho zprávou, když mezi nimi
 * nic dalšího nenapsal on ani ona a nic z toho mezitím nesmazal výmaz člověka. Starší zprávy Báry se nepočítají. Struktura rozhovoru, ne text: jestli je to otázka
 * a co „Ano“ znamená, posoudí model (ADR 0041). Výběr záznamů je týž, po kterém zmizí rychlé odpovědi
 * ({@see QuickReplies::lastSeqs()}): odpověď Báry nebo cokoli, co píše on. Čte v rozhovoru a firmě z kontextu volajícího.
 */
final readonly class AnsweredQuestion
{
    public function __construct(private EntryKinds $kinds) {}

    /**
     * Otázka, na kterou odpovídá jeho záznam `$entry`; `$card` je jeho odpověď na kartu z {@see CardAnswers::answers()},
     * když nějaká je. `null`, když na nic neodpovídá (záznam není jeho zpráva, nebo před ní žádná zpráva Báry není).
     *
     * @param  array{in_reply_to: array<string, mixed>|null}|null  $card
     */
    public function of(ConversationEntry $entry, ?array $card): ?string
    {
        $question = $card['in_reply_to']['question'] ?? null;
        if (is_string($question)) {
            return $question;
        }
        $his = $this->kinds->writtenBy(EntryAuthor::Tradesman);
        if (! in_array($entry->kind, $his, true)) {
            return null;
        }
        $previous = ConversationEntry::query()->where('user_id', $entry->user_id)->where('seq', '<', $entry->seq)
            ->whereIn('kind', [TextAssistantKind::NAME, ...$his, ...$this->removedSpeech()])->orderByDesc('seq')->first();
        $text = $previous === null || in_array($previous->kind, $his, true) ? null : $this->kinds->stored($previous->kind)->view($previous)->text;

        return $text === null || trim($text) === '' ? null : $text;
    }

    /**
     * Druhy, které v řeči drží místo, ale model je v historii nedostane (místo po smazané zprávě, #1569): co tam stálo,
     * se neví, takže jeho zpráva za takovým místem na starší zprávu Báry nenavazuje.
     * TODO(#1569): {@see QuickReplies::lastSeqs()} smazané místo nezná a u starší otázky může možnosti nabídnout znovu.
     *
     * @return list<string>
     */
    private function removedSpeech(): array
    {
        return array_values(array_diff($this->kinds->outsideHistory(), $this->kinds->asides()));
    }
}
