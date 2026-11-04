<?php

namespace App\Domain\Assistant\Tools;

use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\TurnKey;
use App\Domain\Proposals\Types\Question\QuestionContent;
use App\Domain\Proposals\Types\Question\QuestionContents;
use App\Domain\Proposals\Types\Question\QuestionType;
use App\Support\Tenancy\CompanyContext;

/**
 * Otázka řemeslníkovi z volání nástroje (#345, návrh §1.4): jediné místo, kde nástroj tahu
 * otázku položí (`ask_tradesman`, později `note_from_customer` podle G3). Subjekt dává tah, nikdy
 * argument modelu; návrh nese klíč, tah a volání, takže obnovený tah druhou otázku nepoloží.
 * Kolik otázek tah položí, kód neomezuje (#345 Q1): každé volání je vlastní otázka.
 *
 * Co se ptá, určuje obsah z parametru (`kind` a pole modulu obsahu {@see QuestionContent}, který
 * ho ověří): nový druh otázky je nový modul obsahu, ne kopie tohoto kódu.
 */
final readonly class TurnQuestion
{
    public function __construct(
        private Proposals $proposals,
        private TurnSubjects $subjects,
        private QuestionContents $contents,
        private TurnJournal $journal,
    ) {}

    /**
     * Položí otázku s obsahem `$content`; model dostane `$asked`, nebo důvod, proč nešla položit.
     * Nástroj, který v témž volání provede i jinou akci (podržení termínu), dá otázce vlastní klíč
     * odvozený z klíče volání (`$key`, {@see TurnKey::question()}).
     *
     * @param  array<string, mixed>  $content
     */
    public function ask(ToolCall $call, ToolRun $run, array $content, string $asked, ?string $key = null): ToolOutcome
    {
        $subject = $this->subjects->proposalSubjectOf($run->turn);
        $result = $this->proposals->raise($run->actor(), $run->proposal($call, QuestionType::NAME, $subject, $content, $key));

        return ToolOutcome::ofProposal($result, $asked, 'Otázku nešlo položit');
    }

    /**
     * Položil už tah řemeslníkovi z volání nástroje otázku, která nahrazuje předání? Rozhoduje modul
     * obsahu ({@see QuestionContent::replacesHandoff()}), ne druh (#345 Q2). Počítají se otázky
     * z volání tahu i otázky, které volání zajistilo mimo tah a které ještě nemusí existovat
     * (otázka srážky z konzumenta logu, {@see ToolOutcome::$pendingQuestion}). Otázky jiných tahů
     * a předání tahu (`TurnHandoff`, bez volání) se nepočítají; obsah, který registr nezná,
     * předání nenahradí (fail-closed).
     */
    public function askedIn(AssistantTurn $turn): bool
    {
        $asked = CompanyContext::run($turn->companyId, fn () => Proposal::query()
            ->where('turn_id', $turn->id)->where('type', QuestionType::NAME)->whereNotNull('tool_call_id')->get(['payload'])
            ->map(fn (Proposal $question) => $question->payload['kind'] ?? null)->all());

        foreach ([...$asked, ...$this->journal->steps($turn)->pendingQuestions()] as $kind) {
            if (is_string($kind) && $this->contents->find($kind)?->replacesHandoff() === true) {
                return true;
            }
        }

        return false;
    }
}
