<?php

namespace App\Domain\Assistant\ClaimChecks\Facts;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\ClaimChecks\ClaimCheck;
use App\Domain\Assistant\Subjects\TurnClock;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Assistant\Tools\TurnQuestion;
use App\Domain\Proposals\PendingProposals;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\TurnOrigins;
use App\Domain\Proposals\Types\Question\QuestionContents;
use App\Domain\Proposals\Types\Question\QuestionType;
use App\Support\Time\IsoTimeRange;

/**
 * Podklad kontroly {@see ClaimCheck::TRADESMAN_QUESTION} z otázek, které myšlení řemeslníkovi k subjektu položilo
 * v dřívějších zamyšleních a které u něj pořád čekají (#1281 A3, živé ověření A2b): Bára pak zákazníkovi po pravdě
 * smí napsat „zeptala jsem se, ozvu se vám“, i když se ptala už dřív. Otázku z téhož tahu dává kontrole
 * {@see TurnQuestion::askedContents()}, tady by byla dvakrát. Jen karty z myšlení ({@see TurnOrigins::thinkingAmong()}):
 * otázku z rozhovoru se zákazníkem nebo s řemeslníkem má v podkladech její vlastní tah. Tvar je stejný jako tam:
 * `id`, čas v pásmu firmy a `question`, znění pro člověka bez pokynů pro Báru; možnosti karty ne, ty by mohly podepřít
 * cenu nebo termín. Čte ve firmě z `CompanyContext::run()` volajícího.
 */
final readonly class AskedByThinking
{
    public function __construct(private PendingProposals $pending, private TurnSubjects $subjects, private TurnOrigins $origins, private QuestionContents $contents) {}

    /**
     * @return list<array{kind: string, content: array<string, mixed>}>
     */
    public function before(AssistantTurn $turn): array
    {
        $earlier = array_values(array_filter(
            $this->pending->ofMerged($this->subjects->proposalSubjectOf($turn), QuestionType::NAME),
            fn (Proposal $question): bool => $question->turn_id !== null && $question->turn_id !== $turn->id,
        ));
        $thinking = $this->origins->thinkingAmong(array_map(fn (Proposal $question): string => (string) $question->turn_id, $earlier));
        $timezone = TurnClock::timezone();
        $facts = [];

        foreach ($earlier as $question) {
            if (! in_array(strtolower((string) $question->turn_id), $thinking, true)) {
                continue;
            }
            $asked = $this->contents->tryOf($question->payload)?->plainQuestion($question->payload);
            $facts[] = ['kind' => ClaimCheck::TRADESMAN_QUESTION, 'content' => [
                'id' => $question->id,
                'created_at' => $question->created_at === null ? '' : IsoTimeRange::instantIn($question->created_at, $timezone),
                ...($asked === null ? [] : ['question' => $asked]),
            ]];
        }

        return $facts;
    }
}
