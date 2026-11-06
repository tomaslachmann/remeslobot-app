<?php

namespace App\Domain\Assistant\Tools;

use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Subjects\PendingQuestions;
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
 * otázku položí (`ask_tradesman`, `note_from_customer` podle G3). Subjekt dává tah, nikdy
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
        private PendingQuestions $pending,
    ) {}

    /**
     * Položí otázku s obsahem `$content`; model dostane `$asked`, nebo důvod, proč nešla položit.
     * Nástroj, který v témž volání provede i jinou akci (podržení termínu), dá otázce vlastní klíč
     * odvozený z klíče volání (`$key`, {@see TurnKey::question()}).
     *
     * @param  array<string, mixed>  $content
     */
    public function ask(ToolCall $call, ToolRun $run, array $content, string $asked, ?string $key = null, ?string $replaces = null): ToolOutcome
    {
        $subject = $this->subjects->proposalSubjectOf($run->turn);
        $proposal = $run->proposal($call, QuestionType::NAME, $subject, $content, $key);
        $result = $replaces === null
            ? $this->proposals->raise($run->actor(), $proposal)
            : $this->proposals->supersede($run->actor(), strtolower($replaces), $proposal);

        if ($replaces !== null && $result->rejectionCode('') === 'already_decided') {
            return ToolOutcome::fromAction($result, 'Otázka už je vyřízená. Ptej se jen na novou informaci nebo změnu.');
        }

        return ToolOutcome::ofProposal($result, $asked, 'Otázku nešlo položit');
    }

    /** Stavový dotaz odkazuje na existující otázku a žádnou novou nezapisuje. */
    public function waiting(ToolRun $run, string $id): ToolOutcome
    {
        $turn = $run->turn;
        $questions = CompanyContext::run($turn->companyId, fn () => $this->pending->of($turn, $this->subjects->proposalSubjectOf($turn)));
        foreach ($questions as $question) {
            if ($question['id'] === strtolower($id) && $question['supersedable'] && $question['kind'] !== null) {
                return new ToolOutcome('Otázka už čeká na řemeslníka. Znovu ji nepokládej a nic neslibuj.', pendingQuestion: $question['kind']);
            }
        }

        return ToolOutcome::error('Tato otázka už nečeká nebo nepatří k této místnosti.');
    }

    /**
     * Položil už tah řemeslníkovi z volání nástroje otázku, která nahrazuje předání? Rozhoduje modul
     * obsahu ({@see QuestionContent::replacesHandoff()}), ne druh (#345 Q2). Počítají se otázky
     * z volání tahu i otázky, které volání zajistilo mimo tah a které ještě nemusí existovat
     * (otázka srážky z konzumenta logu, {@see ToolOutcome::$pendingQuestion}). Otázka z dřívějšího
     * tahu se počítá jen při výslovném odkazu na čekání v aktuálním tahu. Obsah, který registr
     * nezná, předání nenahradí (fail-closed).
     */
    public function askedIn(AssistantTurn $turn): bool
    {
        $asked = CompanyContext::run($turn->companyId, fn () => Proposal::query()
            ->where('turn_id', $turn->id)->where('type', QuestionType::NAME)->whereNotNull('tool_call_id')->get(['payload'])
            ->map(fn (Proposal $question) => $question->payload['kind'] ?? null)->all());

        foreach ($asked as $kind) {
            if (is_string($kind) && $this->contents->find($kind)?->replacesHandoff() === true) {
                return true;
            }
        }

        foreach ($this->journal->steps($turn)->pendingQuestions() as $kind) {
            $content = $this->contents->find($kind);
            if ($content !== null && ($content->replacesHandoff() || $content->supersedable())) {
                return true;
            }
        }

        return false;
    }
}
