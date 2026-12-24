<?php

namespace App\Domain\Assistant\Tools\AskForDecision\InAnswer;

use App\Domain\Actions\Rejection;
use App\Domain\Ai\Canonical\UnsupportedFormatVersion;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Internal\TurnRestore;
use App\Domain\Assistant\Internal\TurnSteps;
use App\Domain\Assistant\Modes\AsksInAnswer;
use App\Domain\Assistant\Tools\AskForDecision\AskForDecisionTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Conversation\Kinds\QuestionCards;
use App\Domain\Conversation\Kinds\TextAssistant\QuickReplies;
use App\Domain\Proposals\TurnKey;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use InvalidArgumentException;

/**
 * Otázka `ask_for_decision` v režimu, kde je řemeslník v rozhovoru ({@see AsksInAnswer}, #1816): žádná karta, nic
 * nečeká. Volání nic nezapíše; otázka se z deníku tahu ({@see self::of()}) připojí na konec závěrečné odpovědi Báry
 * a její možnosti jsou rychlé odpovědi pod ní ({@see QuickReplies}). Ťuknutí je obyčejná zpráva řemeslníka.
 *
 * Možnosti musí mít tvar rychlých odpovědí, jinak model dostane chybu a může volání opravit (review #1869 S1: nic se
 * tiše nezahodí). Na jednu odpověď jedna otázka: k jedné zprávě patří jedna sada tlačítek. Odpověď vrácená Báře
 * s výtkou ({@see TurnSteps::returnedAnswers()}) ale neodešla, takže po ní smí otázku položit znovu a do odpovědi jde
 * poslední (#1889: otázka jde kontrolou částek s odpovědí a jinak by v ní částku opravit nešlo). Obnovený tah čte
 * totéž z deníku a vlastní volání pod týmž klíčem za druhou otázku nepovažuje.
 *
 * Otázka, položená i odmítnutá, je součást odpovědi ({@see ToolOutcome::inAnswer()}, #1717): do paměti nástrojů se neuloží. Co
 * z ní odešlo, nese záznam odpovědi (text a rychlé odpovědi); otázka z odmítnutého pokusu nebo z odpovědi, kterou
 * kontrola nahradila větou, by v paměti zůstala jako položená, i když ji řemeslník neviděl.
 */
final readonly class QuestionInAnswer
{
    /** Výsledek pro model: otázka je součást odpovědi, ne karta; bez slovníku mechaniky (rozhodnutí zakladatele 9. 12. 2026). TODO(#746): bez evalu. */
    public const string ASKED = 'Otázka i možnosti se mu ukážou na konci tvé odpovědi. '
        .'Do odpovědi ji znovu nepiš, možnosti nevyjmenovávej a nepopisuj, kde je najde; napiš jen to, co k ní patří (třeba proč se ptáš), nebo nic. Jeho odpověď přijde jako další zpráva.';

    /** Možnosti, které jako rychlé odpovědi neprojdou; `%d` jsou meze z {@see QuickReplies}. */
    public const string OPTIONS = 'V rozhovoru dej otázce %d až %d různých možností, každou nejvýš na %d znaků, nebo žádnou, když je otevřená. Nic se nepoložilo.';

    public const string ONE_PER_ANSWER = 'Jednu otázku už v téhle odpovědi máš; další polož, až na ni odpoví. Tahle se nepoložila.';

    /** Doplněk výtky odpovědi, která nesla otázku (#1889): otázka šla kontrolou s ní a opravit ji jde jen novým voláním. */
    public const string IN_REBUKE = 'Otázka, kterou jsi v tahu položila nástrojem '.AskForDecisionTool::NAME.', je i s možnostmi součást téhle odpovědi a kontrola ji četla s ní. '
        .'Je-li částka z nálezu v otázce nebo v možnostech, polož otázku znovu (zavolej '.AskForDecisionTool::NAME.') s opravou; do odpovědi půjde ta nová. Když ji znovu nepoložíš, zůstane původní.';

    /** Obnovu tahu bere až při čtení: {@see TurnRestore} stojí na katalogu nástrojů, ve kterém je i tenhle nástroj. */
    public function __construct(private TurnJournal $journal) {}

    public function ask(ToolCall $call, ToolRun $run): ToolOutcome
    {
        $options = $call->input['options'] ?? [];

        try {
            if ($options !== []) {
                QuickReplies::check($options);
            }
        } catch (Rejection) {
            return ToolOutcome::error(sprintf(self::OPTIONS, QuickReplies::MIN, QuickReplies::MAX, QuickReplies::MAX_LENGTH))->inAnswer();
        }

        $steps = $this->journal->steps($run->turn);
        $attempt = $steps->returnedAnswers((int) $steps->lastReply()?->seq);
        foreach ($this->asked($run->turn, except: $run->idempotencyKey) as $asked) {
            if ($steps->returnedAnswers($asked['reply_seq']) === $attempt) {
                return ToolOutcome::error(self::ONE_PER_ANSWER)->inAnswer();
            }
        }

        return (new ToolOutcome(self::ASKED))->inAnswer();
    }

    /**
     * Otázka, kterou Bára v tahu položila do odpovědi, s možnostmi (prázdné u otevřené); `null`, když se neptala.
     * Po vrácené odpovědi mohla otázku položit znovu: platí poslední.
     *
     * @return array{question: string, options: list<string>, proposal_ids: list<string>}|null
     */
    public function of(AssistantTurn $turn): ?array
    {
        $asked = $this->asked($turn);
        $last = $asked === [] ? null : $asked[array_key_last($asked)];

        return $last === null ? null : ['question' => $last['question'], 'options' => $last['options'], 'proposal_ids' => $last['proposal_ids']];
    }

    /**
     * Úspěšné otázky tahu v pořadí, s krokem odpovědi modelu, která je položila, a s čekajícími kartami, na které se
     * ptají (`proposal_ids`; volání je ověřilo, {@see AskedCards}).
     *
     * @return list<array{reply_seq: int, question: string, options: list<string>, proposal_ids: list<string>}>
     */
    private function asked(AssistantTurn $turn, ?string $except = null): array
    {
        $asked = [];
        foreach ($this->journal->steps($turn)->toolResults() as $result) {
            $key = TurnKey::call($turn->id, (int) $result->reply_seq, (int) $result->tool_index);
            if ($result->tool_name !== AskForDecisionTool::NAME || $result->is_error || $key === $except) {
                continue;
            }

            try {
                $call = app(TurnRestore::class)->callUnder($turn, $key, AskForDecisionTool::NAME);
            } catch (InvalidArgumentException|ModelNotFoundException|UnsupportedFormatVersion) {
                continue;
            }
            $question = $call?->input['question'] ?? null;
            $options = $call?->input['options'] ?? [];
            if (is_string($question) && is_array($options)) {
                $asked[] = [
                    'reply_seq' => (int) $result->reply_seq, 'question' => trim($question),
                    'options' => $options === [] ? [] : QuickReplies::stored([QuickReplies::FIELD => $options]) ?? [],
                    'proposal_ids' => QuestionCards::stored([QuestionCards::FIELD => $call?->input['proposal_ids'] ?? []]) ?? [],
                ];
            }
        }

        return $asked;
    }
}
