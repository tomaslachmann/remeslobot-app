<?php

namespace App\Domain\Assistant\Tools\AskForDecision;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Proposals\PendingProposals;
use App\Domain\Proposals\Types\ProposalWording;
use App\Domain\Proposals\Types\Question\QuestionContent;
use App\Domain\Proposals\Types\Question\QuestionContents;
use App\Domain\Proposals\Types\Question\QuestionType;
use App\Support\Tenancy\CompanyContext;

/**
 * Karty subjektu tahu, kterými řemeslník už rozhoduje o věci (termín, předání; #1181): jedno rozhodnutí je jedna
 * karta. Kdo na ni má kartu, ptát se druhou otázkou nemá; pojistka `group_key` (#226) hlídá jen stejné znění,
 * tohle stejnou věc. Karta se pozná podle subjektu a obsahu ({@see QuestionContent::awaitsDecision()}),
 * ne podle podobnosti textu (ADR 0041). Karty ze spojených míst počítají také ({@see PendingProposals::ofMerged()}).
 */
final readonly class OpenDecisionCards
{
    /** Pro model, když na rozhodnutí karta čeká; `%s` je ID karty, druhé `%s` její znění (nebo nic). */
    public const string ALREADY_DECIDING = 'Řemeslník už rozhoduje o téhle věci na kartě (id %s%s). Druhou otázku nepokládej, odpověď přijde z karty.';

    public function __construct(
        private TurnSubjects $subjects,
        private PendingProposals $pending,
        private QuestionContents $contents,
        private ProposalWording $wording,
    ) {}

    /** Text pro model s nejstarší takovou kartou, nebo `null`, když žádná nečeká. */
    public function refusal(AssistantTurn $turn): ?string
    {
        $subject = $this->subjects->proposalSubjectOf($turn);
        $card = CompanyContext::run($turn->companyId, function () use ($subject): ?array {
            foreach ($this->pending->ofMerged($subject, QuestionType::NAME) as $proposal) {
                if ($this->contents->tryOf($proposal->payload)?->awaitsDecision($proposal->payload) === true) {
                    return [$proposal, $this->wording->of($proposal)];
                }
            }

            return null;
        });

        return $card === null ? null : sprintf(self::ALREADY_DECIDING, $card[0]->id, $card[1] === null ? '' : ': '.$card[1]);
    }
}
