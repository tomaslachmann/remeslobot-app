<?php

namespace App\Domain\Assistant\Subjects;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Internal\TurnRecord;
use App\Domain\Proposals\Actions\SupersedeProposal;
use App\Domain\Proposals\PendingProposals;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\Question\QuestionType;
use App\Support\Time\IsoTimeRange;
use Illuminate\Support\Str;

/**
 * Čekající otázky řemeslníkovi k subjektu, jak je smí znát tah (čte v kontextu firmy volajícího).
 * Co model má, to může prozradit i přes zákaz, a zákazník je cizí člověk, proto kontext nese jen
 * `id` a čas (zakladatel 7. 11. 2026: „Text jen z tahů zákazníka“). Otázka, kterou položil tah téhož
 * režimu a kterou jde nahradit, má navíc `replaceable` a svůj text, když nějaký má: je to věta parťáka
 * k tomuto rozhovoru. Předání z tvrzení `handoff` text nemá, nahradit ho ale jde (#221). Bez záznamu
 * tahu nic z toho není (fail-closed). Možnosti ani druh obsahu se neposílají, druh prozrazuje pravidla firmy.
 *
 * Člověk ví, na co se už ptal, i když řemeslník mezitím místnost přiřadil (#619): čte se i ze spojených
 * subjektů. Text navíc jen z tahu nad některým z nich, ať po vrácení přiřazení nejde do cizího rozhovoru.
 */
final readonly class PendingQuestions
{
    public function __construct(
        private PendingProposals $proposals,
        private QuestionType $questions,
    ) {}

    /** @return list<array{id: string, created_at: string, text?: string, replaceable?: true}> */
    public function of(AssistantTurn $turn, SubjectRef $subject): array
    {
        return $this->view($turn, $this->pending($subject));
    }

    /**
     * Čekající otázky s druhem obsahu `$kind`, ve stejné podobě jako {@see of()}: druh se nevrací.
     *
     * @return list<array{id: string, created_at: string, text?: string, replaceable?: true}>
     */
    public function ofKind(AssistantTurn $turn, SubjectRef $subject, string $kind): array
    {
        return $this->view($turn, array_values(array_filter($this->pending($subject), fn (Proposal $question) => ($question->payload['kind'] ?? null) === $kind)));
    }

    /** Druh obsahu čekající otázky `$id` k subjektu; `null`, když taková otázka nečeká. */
    public function kindOf(SubjectRef $subject, string $id): ?string
    {
        foreach ($this->pending($subject) as $question) {
            if ($question->id === $id) {
                $kind = $question->payload['kind'] ?? null;

                return is_string($kind) ? $kind : null;
            }
        }

        return null;
    }

    /**
     * Čeká otázka `$id` a tah ji přesto nahradit nesmí? Vyřízenou otázku nebo otázku odjinud
     * nechá na akci nahrazení, ta vrátí `already_decided` nebo `invalid_predecessor`.
     */
    public function refusesReplacing(AssistantTurn $turn, SubjectRef $subject, string $id): bool
    {
        $questions = $this->pending($subject);
        $listed = array_filter($questions, fn (Proposal $question) => $question->id === $id) !== [];

        return $listed && ! array_key_exists($id, $this->replaceable($turn, $questions));
    }

    /**
     * Subjekt, pod kterým otázka `$id` ze spojených subjektů opravdu leží, i vyřízená, ať akce nahrazení
     * řekne proč ne. Nástupce vzniká tam, kde je předchůdce ({@see SupersedeProposal}), a po vrácení
     * přiřazení tam zůstane. Otázka odjinud vrátí `$subject`: akce ji odmítne jako dřív.
     */
    public function holderOf(SubjectRef $subject, string $id): SubjectRef
    {
        $holder = Str::isUuid($id)
            ? Proposal::query()->whereKey($id)->where('subject_type', $subject->type)->whereIn('subject_id', $this->proposals->mergedIds($subject))->value('subject_id')
            : null;

        return is_string($holder) ? new SubjectRef($subject->type, $holder) : $subject;
    }

    /**
     * Otázky v jediné podobě, jakou smí tah znát: `id`, čas s posunem pásma firmy ({@see TurnClock}, #663),
     * u otázky, kterou smí nahradit, `replaceable` a text, když nějaký má. Bez možností a druhu.
     *
     * @param  list<Proposal>  $questions
     * @return list<array{id: string, created_at: string, text?: string, replaceable?: true}>
     */
    public function view(AssistantTurn $turn, array $questions): array
    {
        if ($questions === []) {
            return [];
        }
        $replaceable = $this->replaceable($turn, $questions);
        $timezone = TurnClock::timezone();

        return array_map(fn (Proposal $question) => [
            'id' => $question->id,
            'created_at' => $question->created_at === null ? '' : IsoTimeRange::instantIn($question->created_at, $timezone),
            ...(isset($replaceable[$question->id]) ? ['text' => $replaceable[$question->id]] : []),
            ...(array_key_exists($question->id, $replaceable) ? ['replaceable' => true] : []),
        ], $questions);
    }

    /** @return list<Proposal> */
    private function pending(SubjectRef $subject): array
    {
        return $this->proposals->ofMerged($subject, QuestionType::NAME);
    }

    /**
     * Otázky, které smí tah nahradit, podle ID; hodnota je jejich text, který smí číst, nebo `null`,
     * když obsah text nemá (předání z tvrzení `handoff`, #221).
     *
     * @param  list<Proposal>  $questions
     * @return array<string, ?string>
     */
    private function replaceable(AssistantTurn $turn, array $questions): array
    {
        $turnIds = array_values(array_filter(array_map(fn (Proposal $question) => $question->turn_id, $questions)));
        $askedOver = TurnRecord::query()->whereIn('id', $turnIds)->where('mode', $turn->mode)->pluck('subject_id', 'id')->all();
        $replaceable = [];
        $merged = [];
        foreach ($questions as $question) {
            if (! isset($askedOver[(string) $question->turn_id]) || ! $this->questions->canSupersede($question->payload)) {
                continue;
            }
            $merged[$question->subject_id] ??= $this->proposals->mergedIds(new SubjectRef($question->subject_type, $question->subject_id));
            if (in_array($askedOver[(string) $question->turn_id], $merged[$question->subject_id], true)) {
                $text = $question->payload['text'] ?? null;
                $replaceable[$question->id] = is_string($text) ? $text : null;
            }
        }

        return $replaceable;
    }
}
