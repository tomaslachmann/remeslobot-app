<?php

namespace App\Domain\Proposals\Types\Question\Contents\PhoneContact;

use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\PhoneContact\PhoneContactQuestion;
use App\Domain\Proposals\Subjects\Conversation\ConversationSubject;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\Question\QuestionType;

/** Karta „Je to zákazník?“ ({@see PhoneContactContent}), jak ji založí příjem zprávy. */
final readonly class PhoneContactCard implements PhoneContactQuestion
{
    public function card(string $userId, string $phone, string $heldId): RaiseProposal
    {
        return new RaiseProposal(
            QuestionType::NAME,
            ConversationSubject::NAME,
            $userId,
            PhoneContactContent::content($phone),
            "contact_held:{$heldId}",
            groupKey: RaiseProposal::groupKey(QuestionType::NAME, new SubjectRef(ConversationSubject::NAME, $userId), PhoneContactContent::NAME.':'.$phone),
        );
    }
}
