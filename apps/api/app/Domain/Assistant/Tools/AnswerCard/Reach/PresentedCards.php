<?php

namespace App\Domain\Assistant\Tools\AnswerCard\Reach;

use App\Domain\Assistant\Internal\TurnRecord;
use App\Domain\Assistant\Internal\TurnStepKind;
use App\Domain\Assistant\Internal\TurnStepRecord;
use App\Domain\Assistant\Subjects\Conversation\AnsweredQuestion;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Conversation\ConversationEntry;
use App\Domain\Conversation\EntryIds;
use App\Domain\Conversation\Kinds\EntryKinds;
use App\Domain\Conversation\Kinds\QuestionCards;
use App\Domain\Conversation\Kinds\SystemInput;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\TurnKey;

/**
 * Které karty ukazuje poslední odpověď Báry ({@see CardInReach}, ADR 0049). Když s ní odešla otázka
 * nástrojem, platí jen její seznam karet, i když je prázdný. Otázka z vráceného pokusu nebo nahrazené
 * odpovědi v záznamu není ({@see QuestionCards}). Bez otázky rozhodují fakta z tahu (ADR 0041):
 *
 * - tah kartu založil (`proposals.turn_id`),
 * - výsledek jeho nástroje o čekající kartě mluvil ({@see ToolOutcome::$waitingCardId}: založená, nebo tatáž už čekala),
 * - odmítnutí nad kartou ({@see ToolOutcome::about()}) bylo to poslední, co tah nástroji udělal: Bára po něm už nic
 *   nezařizovala a jen odpověděla, tedy se doptala (odmítnutí, po kterém tah zkusil cokoli dalšího, nepředkládá, kolo 1 S1),
 * - výsledek žádosti o podpis nese kartu, která po ní dál čeká (`answer_card`, kolo 3 S1),
 * - karta vznikla z provedení karty (`proposals.follows_id`), kterou tah vyřídil (krok s `proposal_id`) nebo jejíž
 *   výsledek dostal jako vstup: „Zrušeno. Mám mu to napsat?“ (kolo 2 S3). Jen když už byla, když Bára odpovídala: krok
 *   s `proposal_id` má i karta, kterou tah jen založil, a co z ní vznikne až po odpovědi, předložené není (patří mezi
 *   karty, které přišly po odpovědi, kolo 3 L1).
 *
 * O čem mluvily výsledky nástrojů, předkládá jen odpověď, kterou tah skončil: ta je zapsaná až po všech jeho krocích. Větu,
 * kterou nechal uprostřed práce (Hlídač po stažení karty), napsal dřív, než její krok a další kroky vznikly, takže o jejich
 * kartách nemluví (review #2311 kolo 7 S1). Pozná se podle klíče odpovědi ({@see TurnKey::final()}), ne podle času: krok má čas databáze a odpověď čas aplikace.
 *
 * Odpověď bez tahu (zpráva od systému) nepředkládá nic, místo po smazané odpovědi ({@see AnsweredQuestion::speaks()}) taky ne. Čte v rozhovoru a firmě z kontextu volajícího.
 */
final readonly class PresentedCards
{
    public function __construct(private EntryKinds $kinds, private AnsweredQuestion $asked) {}

    /** @return list<string> ID karet malými písmeny */
    public function by(ConversationEntry $reply): array
    {
        if ($reply->turn_id === null || ! $this->asked->speaks($reply)) {
            return [];
        }
        $question = QuestionCards::stored($reply->body);
        if ($question !== null) {
            return $question;
        }

        $results = TurnStepRecord::query()->where('turn_id', $reply->turn_id)->where('kind', TurnStepKind::ToolResult)->orderBy('seq')->get();
        $last = $results->last();
        $ids = [];
        $settled = $this->outcomesTaken($reply);
        $endsTurn = $reply->id === EntryIds::derived(TurnKey::final($reply->turn_id));
        foreach ($results as $step) {
            if ($endsTurn && (! $step->is_error || $step === $last)) {
                $ids = [...$ids, ...($step->presented_proposal_ids ?? [])];
            }
            if (! $step->is_error && $step->proposal_id !== null) {
                $settled[] = $step->proposal_id;
            }
        }
        $raised = Proposal::query()->where('turn_id', $reply->turn_id)->pluck('id')->all();
        $following = $settled === [] ? [] : Proposal::query()->whereIn('follows_id', $settled)->where('created_at', '<=', $reply->created_at->format('Y-m-d H:i:s.uP'))->pluck('id')->all();

        return array_values(array_unique(array_map(strtolower(...), array_filter([...$ids, ...$raised, ...$following], is_string(...)))));
    }

    /**
     * Karty, jejichž výsledek od systému tah odpovědi `$reply` dostal jako vstup (záznamy s `proposal_id`, které tah
     * spouštějí, v rozsahu vstupů tahu).
     *
     * @return list<string>
     */
    private function outcomesTaken(ConversationEntry $reply): array
    {
        $turn = TurnRecord::query()->find($reply->turn_id);
        $seq = function (?string $entryId): ?int {
            $value = $entryId === null ? null : ConversationEntry::query()->whereKey($entryId)->value('seq');

            return is_numeric($value) ? (int) $value : null;
        };
        $until = $seq($turn?->last_input_id);
        if ($until === null) {
            return [];
        }

        return array_values(array_filter(ConversationEntry::query()->where('user_id', $reply->user_id)->whereIn('kind', $this->kinds->systemInputs())
            ->whereJsonContains('body', [SystemInput::STARTS_TURN => true])->whereNotNull('proposal_id')
            ->where('seq', '>', $seq($turn?->after_input_id) ?? 0)->where('seq', '<=', $until)->pluck('proposal_id')->all(), is_string(...)));
    }
}
