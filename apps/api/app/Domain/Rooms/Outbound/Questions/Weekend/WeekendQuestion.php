<?php

namespace App\Domain\Rooms\Outbound\Questions\Weekend;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Proposals\Types\Question\Contents\WeekendReminders\WeekendRemindersContent;
use App\Domain\Proposals\Types\Question\QuestionType;
use App\Domain\Rooms\Outbound\Questions\ClosingNote;
use App\Domain\Rooms\Outbound\Questions\Notes\Cards\CardsClosedNote;
use App\Domain\Rooms\Outbound\Questions\WithdrawalQuestion;
use App\Domain\Rooms\Outbound\Windows\Weekends\WeekendWindow;
use App\Domain\Rooms\RoomMessage;

/**
 * Připomínka termínu neodešla, protože řemeslník má v okně zpráv víkend výslovně zakázaný
 * ({@see WeekendWindow}): Bára se ho zeptá, jestli zákaz platí i pro připomínky termínů. Stejné
 * pravidlo platí i pro potvrzení termínu zákazníkovi (#673).
 * Jedna otázka na firmu: otevřená nebo zodpovězená otázka další nezaloží, i když se odpověď
 * ještě neprovedla; po provedené odpovědi se už neptá ani okno ({@see WeekendWindow::wider()}).
 */
final readonly class WeekendQuestion implements WithdrawalQuestion
{
    public const string NAME = WeekendRemindersContent::NAME;

    public function __construct(private Proposals $proposals) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function keyPrefix(string $messageId): string
    {
        return "outbound:weekend_reminders:{$messageId}:";
    }

    public function closingNote(RoomMessage $message): ClosingNote
    {
        return new CardsClosedNote;
    }

    public function ask(RoomMessage $message, int $attempt, ?string $reason, ?string $localDate): ?Result
    {
        // Jedna otázka na firmu hlídaná doménově: klíč je za zprávu, druhá místnost by s pevným
        // klíčem narazila na konflikt klíče a zasekla konzumenta (review #186, kolo 5, B-1).
        // Počítá se i zodpovězená: zdržení zapsané před provedením odpovědi se už neptá (kolo 6, S-1).
        if ($this->proposals->wasAsked(QuestionType::NAME, ['kind' => WeekendRemindersContent::NAME])) {
            return null;
        }

        return $this->proposals->raise(Actor::assistant($message->company_id), new RaiseProposal(
            QuestionType::NAME,
            RoomSubject::NAME,
            $message->room_id,
            ['kind' => WeekendRemindersContent::NAME],
            $this->keyPrefix($message->id).$attempt,
        ));
    }
}
