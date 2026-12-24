<?php

namespace App\Domain\Assistant\Subjects\Conversation;

use App\Domain\Conversation\ConversationEntry;
use App\Domain\Conversation\EntryAuthor;
use App\Domain\Conversation\Kinds\EntryKinds;
use App\Domain\Conversation\Kinds\TextAssistant\QuickReplies;
use App\Domain\Conversation\Kinds\TextAssistant\TextAssistantKind;
use App\Support\Tenancy\UserContext;
use Carbon\CarbonImmutable;

/**
 * Jediná definice, na jakou otázku Báry řemeslníkův záznam rozhovoru odpovídá, aby „Ano.“ něco znamenalo (#2064,
 * zakladatel 20. 12. 2026: „Ano, i její poslední otázku (Doporučeno)“): u odpovědi na kartu znění karty
 * ({@see CardAnswers::answers()}, `in_reply_to.question`), jinak poslední zpráva Báry před jeho zprávou, když mezi nimi
 * nic dalšího nenapsal on ani ona. Starší zprávy Báry se nepočítají. Struktura rozhovoru, ne text: jestli je to otázka
 * a co „Ano“ znamená, posoudí model (ADR 0041). Výběr záznamů je týž, po kterém zmizí rychlé odpovědi
 * ({@see QuickReplies::lastSeqs()}): odpověď Báry nebo cokoli, co píše on. Čte v rozhovoru a firmě z kontextu volajícího.
 */
final readonly class AnsweredQuestion
{
    /** Druh záznamu, kterým Bára v rozhovoru odpovídá (i poznámka Hlídače). */
    private const string REPLY = TextAssistantKind::NAME;

    public function __construct(private EntryKinds $kinds) {}

    /**
     * Poslední odpověď Báry v rozhovoru uživatele z kontextu zapsaná před `$before`; `null`, když žádná není. Podle ní se
     * pozná, co před ním stálo, když psal (`CardInReach`). Čas se porovnává na mikrosekundy: vazba by je uřízla a odpověď
     * ze stejné sekundy jako jeho zpráva by se přeskočila.
     */
    public function lastReplyBefore(CarbonImmutable $before): ?ConversationEntry
    {
        return ConversationEntry::query()->where('user_id', UserContext::active())->where('kind', self::REPLY)
            ->where('created_at', '<', $before->format('Y-m-d H:i:s.uP'))->orderByDesc('seq')->first();
    }

    /** Poslední záznam, který do rozhovoru uživatele z kontextu napsal on sám, zapsaný před `$before`; `null`, když žádný není. */
    public function lastOwnBefore(CarbonImmutable $before): ?ConversationEntry
    {
        return ConversationEntry::query()->where('user_id', UserContext::active())->whereIn('kind', $this->kinds->writtenBy(EntryAuthor::Tradesman))
            ->where('created_at', '<', $before->format('Y-m-d H:i:s.uP'))->orderByDesc('seq')->first();
    }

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
            ->whereIn('kind', [self::REPLY, ...$his])->orderByDesc('seq')->first();
        $text = $previous === null || in_array($previous->kind, $his, true) ? null : $this->kinds->stored($previous->kind)->view($previous)->text;

        return $text === null || trim($text) === '' ? null : $text;
    }
}
