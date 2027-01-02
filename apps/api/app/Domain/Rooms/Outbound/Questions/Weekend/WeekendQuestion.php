<?php

namespace App\Domain\Rooms\Outbound\Questions\Weekend;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Informing\About;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Proposals\Types\Question\Contents\WeekendReminders\WeekendRemindersContent;
use App\Domain\Proposals\Types\Question\QuestionType;
use App\Domain\Rooms\Outbound\Questions\ClosingNote;
use App\Domain\Rooms\Outbound\Questions\Notes\Cards\CardsClosedNote;
use App\Domain\Rooms\Outbound\Questions\WithdrawalQuestion;
use App\Domain\Rooms\Outbound\Windows\Weekends\WeekendWindow;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Rules\WeekendReminderAgreement;

/**
 * Připomínka termínu neodešla, protože řemeslník má v okně zpráv víkend výslovně zakázaný
 * ({@see WeekendWindow}): Bára se ho zeptá, jestli zákaz platí i pro připomínky termínů. Stejné
 * pravidlo platí i pro potvrzení termínu zákazníkovi (#673).
 * Jedna otázka na firmu: další nezaloží otevřená otázka, odpověď, která se ještě neprovedla, ani dohoda z odpovědi
 * ({@see WeekendReminderAgreement}; tu čte i okno, {@see WeekendWindow::wider()}). Když řemeslník dohodu ukončí, Bára se
 * zeptá znovu, jak karta ukončení říká (#1619), i na zprávu, na kterou se už ptala (zakladatel 27. 12. 2026: „Zeptat se
 * znovu (Recommended)“): klíč otázky proto nese i dohodu, která skončila naposled.
 */
final readonly class WeekendQuestion implements WithdrawalQuestion
{
    public const string NAME = WeekendRemindersContent::NAME;

    public function __construct(private Proposals $proposals, private WeekendReminderAgreement $agreement) {}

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
        // Počítá se i odpověď před provedením a po něm: zdržení zapsané dřív se už neptá (kolo 6, S-1).
        if ($this->proposals->unsettled(QuestionType::NAME, ['kind' => WeekendRemindersContent::NAME]) || $this->agreement->allowed() !== null) {
            return null;
        }
        $ended = $this->agreement->lastVersion();

        return $this->proposals->raise(Actor::assistant($message->company_id), new RaiseProposal(
            QuestionType::NAME,
            RoomSubject::NAME,
            $message->room_id,
            ['kind' => WeekendRemindersContent::NAME],
            $this->keyPrefix($message->id).($ended === null ? '' : "{$ended}:").$attempt,
            about: About::card(),
        ));
    }
}
