<?php

namespace App\Domain\Proposals\PhoneContact;

use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Subjects\Conversation\ConversationSubject;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\Question\Contents\PhoneContact\PhoneContactContent;
use App\Domain\Proposals\Types\Question\QuestionType;

/** Karta „Je to zákazník?“ ({@see PhoneContactContent}), jak ji založí příjem zprávy. */
final readonly class PhoneContactCard
{
    /**
     * Karta v rozhovoru člena `$userId`. U jednoho čísla čeká nejvýš jedna, ať z něj přijde zpráv kolik chce (klíč skupiny).
     *
     * @param  string  $phone  číslo v E.164
     * @param  string  $heldId  zadržená zpráva, kvůli které se Bára ptá
     */
    public static function raise(string $userId, string $phone, string $heldId): RaiseProposal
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
