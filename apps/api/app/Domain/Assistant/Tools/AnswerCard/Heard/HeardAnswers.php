<?php

namespace App\Domain\Assistant\Tools\AnswerCard\Heard;

use App\Domain\Assistant\Internal\TurnRecord;
use App\Domain\Assistant\Internal\TurnStepKind;
use App\Domain\Assistant\Internal\TurnStepRecord;
use App\Domain\Assistant\Subjects\Conversation\AnsweredQuestion;
use App\Domain\Assistant\Subjects\Conversation\ConversationTurnSubject;
use App\Domain\Assistant\Tools\AnswerCard\AnswerCardTool;
use App\Domain\Conversation\ConversationEntry;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Types\Answer;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Proposals\Types\RelayedAnswerType;
use App\Domain\Proposals\Types\SpokenAnswerType;
use App\Support\Tenancy\UserContext;

/**
 * Na které karty řemeslník odpověděl větou v rozhovoru, podle záznamu, ze kterého Bára odpověď zapsala (#1819, PR #2361;
 * zakladatel 24. 12. 2026 ke kontrole, která dostala jeho „Ano, dej mu těch 10 %.“ jako odpověď na jinou zprávu Báry:
 * „Ano, obě v tomto PR (Doporučeno)“). Vazba je uložená v deníku tahu: tah, který jeho záznam vzal jako vstup, má krok
 * úspěšného `answer_card` s kartou ({@see AnswerCardTool}), a karta nese jeho zprávy z toho tahu ({@see Answer::messageOf()}).
 * Text se nečte (ADR 0041). Ťuknutí na kartu sem nepatří, to nese záznam sám (`proposal_id`).
 *
 * Tah s víc jeho zprávami a víc kartami neříká, která věta patřila které kartě: každá jeho zpráva toho tahu nese
 * všechny karty, na které v něm odpověděl. Čte v rozhovoru a firmě z kontextu volajícího.
 */
final readonly class HeardAnswers
{
    public function __construct(private ProposalTypes $types) {}

    /**
     * Karty, na které řemeslník odpověděl větou, podle ID jeho záznamu z `$entries`; záznam bez takové karty chybí.
     *
     * @param  list<ConversationEntry>  $entries  záznamy jednoho rozhovoru
     * @return array<string, list<Proposal>>
     */
    public function cards(array $entries): array
    {
        $seqs = [];
        foreach ($entries as $entry) {
            $seqs[$entry->id] = $entry->seq;
        }
        $turns = $seqs === [] ? [] : TurnRecord::query()->where('subject_type', ConversationTurnSubject::NAME)
            ->where('subject_id', UserContext::active())->whereIn('last_input_id', array_keys($seqs))->get()->all();
        $answered = $this->answeredIn(array_values(array_map(fn (TurnRecord $turn): string => $turn->id, $turns)));
        $after = $answered === [] ? [] : ConversationEntry::query()->whereKey(array_filter(array_map(fn (TurnRecord $turn) => $turn->after_input_id, $turns)))->pluck('seq', 'id')->all();

        $cards = [];
        foreach ($turns as $turn) {
            $from = $after[$turn->after_input_id ?? ''] ?? 0;
            $until = $seqs[$turn->last_input_id ?? ''] ?? 0;
            foreach ($answered[$turn->id] ?? [] as $card) {
                foreach ($seqs as $entryId => $seq) {
                    if ($seq > $from && $seq <= $until) {
                        $cards[$entryId][] = $card;
                    }
                }
            }
        }

        return $cards;
    }

    /**
     * Odpověď na kartu u jeho záznamu ve tvaru, který čte {@see AnsweredQuestion::of()}: znění karet `$cards` pro
     * člověka, bez pokynů pro Báru; `null`, když žádná znění nemá.
     *
     * @param  list<Proposal>  $cards
     * @return array{in_reply_to: array{question: string}, from: null, said_on_card: null}|null
     */
    public function answer(array $cards): ?array
    {
        $questions = array_filter(array_map(function (Proposal $card): ?string {
            $type = $this->types->find($card->type);

            return ($type instanceof RelayedAnswerType ? $type->plainQuestion($card) : null) ?? ($type instanceof SpokenAnswerType ? $type->spokenQuestion($card) : null);
        }, $cards));

        return $questions === [] ? null : ['in_reply_to' => ['question' => implode("\n", $questions)], 'from' => null, 'said_on_card' => null];
    }

    /**
     * Karty, které tahy `$turnIds` vyřídily jeho větou, podle tahu: krok úspěšného `answer_card` s kartou, jejíž
     * odpověď nese jeho zprávy z rozhovoru (žádost o podpis kartu nese taky, ale odpověď na ní není).
     *
     * @param  list<string>  $turnIds
     * @return array<string, list<Proposal>>
     */
    private function answeredIn(array $turnIds): array
    {
        $steps = $turnIds === [] ? [] : TurnStepRecord::query()->whereIn('turn_id', $turnIds)->where('kind', TurnStepKind::ToolResult)
            ->where('tool_name', AnswerCardTool::NAME)->where('is_error', false)->whereNotNull('proposal_id')->orderBy('seq')->get()->all();
        $cards = $steps === [] ? [] : Proposal::query()->whereKey(array_map(fn (TurnStepRecord $step) => $step->proposal_id, $steps))->get()->keyBy('id')->all();

        $answered = [];
        foreach ($steps as $step) {
            $card = $cards[$step->proposal_id ?? ''] ?? null;
            if ($card !== null && Answer::messageOf($card->answer ?? []) !== null && ! in_array($card, $answered[$step->turn_id] ?? [], true)) {
                $answered[$step->turn_id][] = $card;
            }
        }

        return $answered;
    }
}
