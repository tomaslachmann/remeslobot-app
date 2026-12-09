<?php

namespace App\Domain\Assistant\Tools\AskForDecision\InAnswer;

use App\Domain\Actions\Rejection;
use App\Domain\Ai\Canonical\UnsupportedFormatVersion;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Internal\TurnRestore;
use App\Domain\Assistant\Modes\AsksInAnswer;
use App\Domain\Assistant\Tools\AskForDecision\AskForDecisionTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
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
 * tiše nezahodí). Na jednu odpověď jedna otázka: k jedné zprávě patří jedna sada tlačítek. Obnovený tah čte
 * totéž z deníku a vlastní volání pod týmž klíčem za druhou otázku nepovažuje.
 */
final readonly class QuestionInAnswer
{
    /** Výsledek pro model: otázka je součást odpovědi, ne karta. */
    public const string ASKED = 'Otázku řemeslník uvidí na konci tvé odpovědi a možnosti pod ní jako tlačítka. '
        .'Do odpovědi ji znovu nepiš a možnosti nevyjmenovávej; napiš jen to, co k ní patří (třeba proč se ptáš), nebo nic. Jeho odpověď přijde jako další zpráva.';

    /** Možnosti, které jako rychlé odpovědi neprojdou; `%d` jsou meze z {@see QuickReplies}. */
    public const string OPTIONS = 'V rozhovoru dej otázce %d až %d různých možností, každou nejvýš na %d znaků, nebo žádnou, když je otevřená. Nic se nepoložilo.';

    public const string ONE_PER_ANSWER = 'Jednu otázku už v téhle odpovědi máš; další polož, až na ni odpoví. Tahle se nepoložila.';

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
            return ToolOutcome::error(sprintf(self::OPTIONS, QuickReplies::MIN, QuickReplies::MAX, QuickReplies::MAX_LENGTH));
        }

        return $this->asked($run->turn, except: $run->idempotencyKey) === null ? new ToolOutcome(self::ASKED) : ToolOutcome::error(self::ONE_PER_ANSWER);
    }

    /**
     * Otázka, kterou Bára v tahu položila do odpovědi, s možnostmi (prázdné u otevřené); `null`, když se neptala.
     *
     * @return array{question: string, options: list<string>}|null
     */
    public function of(AssistantTurn $turn): ?array
    {
        return $this->asked($turn);
    }

    /** @return array{question: string, options: list<string>}|null */
    private function asked(AssistantTurn $turn, ?string $except = null): ?array
    {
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
                return ['question' => trim($question), 'options' => $options === [] ? [] : QuickReplies::stored([QuickReplies::FIELD => $options]) ?? []];
            }
        }

        return null;
    }
}
