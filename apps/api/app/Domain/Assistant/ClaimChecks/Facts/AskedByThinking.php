<?php

namespace App\Domain\Assistant\ClaimChecks\Facts;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\ClaimChecks\ClaimCheck;
use App\Domain\Assistant\Subjects\PendingQuestions;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Assistant\Tools\TurnQuestion;
use App\Domain\Proposals\PendingProposals;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\TurnOrigins;
use App\Domain\Proposals\Types\Question\QuestionType;

/**
 * Podklad kontroly {@see ClaimCheck::TRADESMAN_QUESTION} z otázek, které myšlení řemeslníkovi k subjektu položilo
 * a které u něj pořád čekají (#1281 A3, živé ověření A2b): Bára pak zákazníkovi po pravdě smí napsat „zeptala jsem
 * se, ozvu se vám“, i když se ptala v dřívějším zamyšlení. Otázky, které kontrole dává už tah sám
 * ({@see TurnQuestion::askedContents()}: položené v tomhle tahu, nebo ty, na které volání tahu odkázalo), se
 * vynechají podle ID, ať je každá v podkladech jednou. Jen karty z myšlení ({@see TurnOrigins::thinkingAmong()}):
 * otázku z rozhovoru se zákazníkem nebo s řemeslníkem má v podkladech její vlastní tah. Obsah skládá totéž místo
 * jako u otázek tahu ({@see PendingQuestions::view()} a {@see TurnQuestion::described()}), takže má stejný tvar
 * i klíče; možnosti karty v něm nejsou, ty by mohly podepřít cenu nebo termín. Čte ve firmě z `CompanyContext::run()`
 * volajícího.
 */
final readonly class AskedByThinking
{
    public function __construct(private PendingProposals $pending, private TurnSubjects $subjects, private TurnOrigins $origins, private PendingQuestions $questions, private TurnQuestion $asked) {}

    /**
     * @return list<array{kind: string, content: array<string, mixed>}>
     */
    public function waiting(AssistantTurn $turn): array
    {
        $known = array_column($this->asked->askedContents($turn), 'id');
        $others = array_values(array_filter(
            $this->pending->ofMerged($this->subjects->proposalSubjectOf($turn), QuestionType::NAME),
            fn (Proposal $question): bool => $question->turn_id !== null && ! in_array($question->id, $known, true),
        ));
        $thinking = $this->origins->thinkingAmong(array_map(fn (Proposal $question): string => (string) $question->turn_id, $others));
        $own = array_values(array_filter($others, fn (Proposal $question): bool => in_array(strtolower((string) $question->turn_id), $thinking, true)));
        $payloads = array_combine(array_map(fn (Proposal $question): string => $question->id, $own), array_map(fn (Proposal $question): array => $question->payload, $own));

        return array_map(
            fn (array $content): array => ['kind' => ClaimCheck::TRADESMAN_QUESTION, 'content' => $content],
            $this->asked->described($this->questions->view($turn, $own), $payloads),
        );
    }
}
