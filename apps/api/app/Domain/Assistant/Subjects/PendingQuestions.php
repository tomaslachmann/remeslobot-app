<?php

namespace App\Domain\Assistant\Subjects;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Internal\TurnRecord;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\Question\QuestionType;

/**
 * Čekající otázky řemeslníkovi k subjektu, jak je smí znát tah (čte v kontextu firmy volajícího).
 * Co model má, to může prozradit i přes zákaz, a zákazník je cizí člověk, proto kontext nese jen
 * `id` a čas (zakladatel 7. 11. 2026: „Text jen z tahů zákazníka“). Text dostane jen otázka, kterou
 * položil tah téhož režimu a kterou jde nahradit: je to věta parťáka k tomuto rozhovoru. Bez záznamu
 * tahu text není (fail-closed). Možnosti ani druh obsahu se neposílají, druh prozrazuje pravidla firmy.
 */
final readonly class PendingQuestions
{
    public function __construct(
        private Proposals $proposals,
        private QuestionType $questions,
    ) {}

    /** @return list<array{id: string, created_at: string, text?: string}> */
    public function of(AssistantTurn $turn, SubjectRef $subject): array
    {
        return $this->view($turn, $this->pending($subject));
    }

    /**
     * Čekající otázky s druhem obsahu `$kind`, ve stejné podobě jako {@see of()}: druh se nevrací.
     *
     * @return list<array{id: string, created_at: string, text?: string}>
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

        return $listed && ! isset($this->readable($turn, $questions)[$id]);
    }

    /**
     * Otázky v jediné podobě, jakou smí tah znát: `id`, čas a text, když ho smí číst. Bez možností a druhu.
     *
     * @param  list<Proposal>  $questions
     * @return list<array{id: string, created_at: string, text?: string}>
     */
    public function view(AssistantTurn $turn, array $questions): array
    {
        $readable = $this->readable($turn, $questions);

        return array_map(fn (Proposal $question) => [
            'id' => $question->id,
            'created_at' => $question->created_at?->utc()->format(DATE_ATOM) ?? '',
            ...(isset($readable[$question->id]) ? ['text' => $readable[$question->id]] : []),
        ], $questions);
    }

    /** @return list<Proposal> */
    private function pending(SubjectRef $subject): array
    {
        return $this->proposals->pendingFor($subject, QuestionType::NAME);
    }

    /**
     * Text podle ID otázky u těch, které smí tah číst a tím pádem i nahradit.
     *
     * @param  list<Proposal>  $questions
     * @return array<string, string>
     */
    private function readable(AssistantTurn $turn, array $questions): array
    {
        $turnIds = array_values(array_filter(array_map(fn (Proposal $question) => $question->turn_id, $questions)));
        $sameMode = TurnRecord::query()->whereIn('id', $turnIds)->where('mode', $turn->mode)->pluck('id')->all();
        $texts = [];
        foreach ($questions as $question) {
            $text = $question->payload['text'] ?? null;
            if (is_string($text) && in_array($question->turn_id, $sameMode, true) && $this->questions->canSupersede($question->payload)) {
                $texts[$question->id] = $text;
            }
        }

        return $texts;
    }
}
