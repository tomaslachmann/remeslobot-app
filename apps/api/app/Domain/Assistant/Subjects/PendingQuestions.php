<?php

namespace App\Domain\Assistant\Subjects;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Proposals\OpenProposal;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\Question\QuestionContents;
use App\Domain\Proposals\Types\Question\QuestionType;

/** Čekající otázky subjektu zákaznického tahu, čtené ve firemním kontextu volajícího. */
final readonly class PendingQuestions
{
    public function __construct(
        private Proposals $proposals,
        private QuestionContents $contents,
    ) {}

    /** @return list<array{id: string, source: string, kind: string|null, text: string|null, options: list<array<string, mixed>>, created_at: string, supersedable: bool}> */
    public function of(AssistantTurn $turn, SubjectRef $subject): array
    {
        return array_map($this->describe(...), $this->proposals->pendingFor($subject, QuestionType::NAME, $turn->id));
    }

    /** @return array{id: string, source: string, kind: string|null, text: string|null, options: list<array<string, mixed>>, created_at: string, supersedable: bool} */
    private function describe(OpenProposal $question): array
    {
        $proposal = $question->proposal;
        $kind = $proposal->payload['kind'] ?? null;
        $text = $proposal->payload['text'] ?? null;

        return [
            'id' => $proposal->id,
            'source' => 'pending_proposal',
            'kind' => is_string($kind) ? $kind : null,
            'text' => is_string($text) ? $text : null,
            'options' => $question->options->choices,
            'created_at' => $proposal->created_at?->utc()->format(DATE_ATOM) ?? '',
            'supersedable' => is_string($kind) && $this->contents->find($kind)?->supersedable() === true,
        ];
    }
}
