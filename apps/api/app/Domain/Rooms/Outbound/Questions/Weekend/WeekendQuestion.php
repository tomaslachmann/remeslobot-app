<?php

namespace App\Domain\Rooms\Outbound\Questions\Weekend;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Proposals\Types\Question\Contents\WeekendReminders\WeekendRemindersContent;
use App\Domain\Proposals\Types\Question\QuestionType;
use App\Domain\Rooms\Outbound\Questions\WithdrawalQuestion;
use App\Domain\Rooms\Outbound\Windows\Weekends\WeekendWindow;
use App\Domain\Rooms\RoomMessage;

/**
 * Připomínka termínu neodešla, protože řemeslník má v okně zpráv víkend výslovně zakázaný
 * ({@see WeekendWindow}): Bára se ho zeptá, jestli zákaz platí i pro připomínky termínů.
 * Jedna otázka na firmu (jeden klíč), dokud neodpoví; po odpovědi se okno už neptá.
 */
final readonly class WeekendQuestion implements WithdrawalQuestion
{
    public const string NAME = WeekendRemindersContent::NAME;

    public function __construct(private Proposals $proposals) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function ask(RoomMessage $message, int $attempt, ?string $reason, ?string $localDate): Result
    {
        return $this->proposals->raise(Actor::assistant($message->company_id), new RaiseProposal(
            QuestionType::NAME,
            RoomSubject::NAME,
            $message->room_id,
            ['kind' => WeekendRemindersContent::NAME],
            'outbound:weekend_reminders',
        ));
    }
}
