<?php

namespace App\Domain\Rooms\Outbound\Questions\Resend;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Commands\ResendMessage\ResendMessageCommand;
use App\Domain\Proposals\Informing\About;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Proposals\Types\Approval\ApprovalType;
use App\Domain\Rooms\Outbound\Actions\RequeueMessage;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\Questions\ClosingNote;
use App\Domain\Rooms\Outbound\Questions\Notes\Cards\CardsClosedNote;
use App\Domain\Rooms\Outbound\Questions\Notes\PossiblySent\PossiblySentNote;
use App\Domain\Rooms\Outbound\Questions\WithdrawalQuestion;
use App\Domain\Rooms\Room;
use App\Domain\Rooms\RoomMessage;

/**
 * „Poslat znovu?“ u zprávy, o které se ani po dohledání neví, jestli došla (`$reason = null`,
 * rozhodnutí zakladatele 3. 11. 2026, bod 5), a „Poslat i tak?“ u zprávy, kterou dispečer
 * stáhl a rozhodnutí nechal řemeslníkovi (`$reason`: `expired`, důvod přeověření). Návrh nese
 * jen odkazy (zprávu, člověka, důvod), větu složí aplikace (rozhodnutí zakladatele 3. 11. 2026:
 * „Odkazy, větu složí aplikace“).
 */
final readonly class ResendQuestion implements WithdrawalQuestion
{
    public const string NAME = 'resend';

    public function __construct(private Proposals $proposals) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function keyPrefix(string $messageId): string
    {
        return "outbound:{$messageId}:";
    }

    /** U zprávy, o které se neví, jestli došla, musí řemeslník vědět, že možná odešla. */
    public function closingNote(RoomMessage $message): ClosingNote
    {
        return $message->status === OutboundStatus::Unknown ? new PossiblySentNote : new CardsClosedNote;
    }

    /** Zprávu, kterou znovu poslat nejde (vrácení přiřazení ji odřízlo od vstupu), nemá smysl nabízet. */
    public function ask(RoomMessage $message, int $attempt, ?string $reason, ?string $localDate): ?Result
    {
        if (! RequeueMessage::resendable($message, $reason)) {
            return null;
        }
        $personId = Room::query()->whereKey($message->room_id)->value('person_id');
        $input = ['message_id' => $message->id, 'person_id' => is_string($personId) ? $personId : null, ...($reason === null ? [] : ['reason' => $reason])];

        return $this->proposals->raise(Actor::assistant($message->company_id), new RaiseProposal(
            ApprovalType::NAME,
            RoomSubject::NAME,
            $message->room_id,
            ['command' => ['type' => ResendMessageCommand::NAME, 'input' => $input]],
            $this->keyPrefix($message->id)."{$attempt}:".($reason ?? 'unknown'),
            about: About::card(),
        ));
    }
}
