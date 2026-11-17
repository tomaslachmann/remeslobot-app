<?php

namespace App\Domain\Push\Categories\Approval;

use App\Domain\Proposals\OpenProposal;
use App\Domain\Proposals\Types\Approval\ApprovalType;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Proposals\Types\SpokenAnswerType;
use App\Domain\Push\Categories\PushCategories;
use App\Domain\Push\Categories\PushCategory;

/**
 * Schválení: věta z obsahu, nebo ze znění, které říká druh; akce Schválit a Zamítnout. Ověření zařízením
 * u návrhu s podpisem řeší telefon, push ho nenahrazuje (`requires_signature` jde v datech).
 */
final readonly class ApprovalPush implements PushCategory
{
    public function __construct(private ProposalTypes $types) {}

    public function name(): string
    {
        return ApprovalType::NAME;
    }

    public function text(OpenProposal $open): string
    {
        $text = PushCategories::payloadText($open);
        if ($text === null) {
            $type = $this->types->get($open->proposal->type);
            $text = $type instanceof SpokenAnswerType ? $type->spokenQuestion($open->proposal) : null;
        }

        return is_string($text) && $text !== '' ? $text : 'Čeká na tebe schválení.';
    }

    public function actions(OpenProposal $open): array
    {
        return [['id' => 'approve', 'title' => 'Schválit'], ['id' => 'decline', 'title' => 'Zamítnout']];
    }
}
