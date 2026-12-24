<?php

namespace App\Domain\Assistant\Gate\RepliesOnCard;

use App\Domain\Actions\Result;
use App\Domain\Assistant\Gate\WithdrawnReply\WithdrawnReplyCard;
use App\Domain\Assistant\Replies\ReplyPendingTemplate;
use App\Domain\Rooms\Outbound\Actions\ClaimMessage;
use App\Domain\Rooms\Outbound\Questions\ClosingNote;
use App\Domain\Rooms\Outbound\Questions\Notes\Cards\CardsClosedNote;
use App\Domain\Rooms\Outbound\Questions\WithdrawalQuestion;
use App\Domain\Rooms\RoomMessage;

/**
 * Dispečer zastavil odpověď, protože řemeslník mezitím řekl, že odpovědi zákazníkům chce nejdřív vidět
 * ({@see ClaimMessage::REPLY_SHOWN_FIRST}, #1446). Stažení se chová jako krok brány {@see RepliesOnCardStep}: tatáž karta
 * `customer_reply` a zákazníkovi „ověřím to a ozvu se“, ale jen když karta opravdu je.
 */
final readonly class ReplyShownFirstQuestion implements WithdrawalQuestion
{
    /** Mezi klíčem zprávy a klíči karty a šablony, které z ní vzniknou. */
    private const string INFIX = 'shown_first';

    public function __construct(private WithdrawnReplyCard $withdrawn) {}

    public function name(): string
    {
        return ClaimMessage::REPLY_SHOWN_FIRST;
    }

    public function keyPrefix(string $messageId): string
    {
        return $this->withdrawn->keyPrefix($messageId, self::INFIX);
    }

    public function closingNote(RoomMessage $message): ClosingNote
    {
        return new CardsClosedNote;
    }

    public function ask(RoomMessage $message, int $attempt, ?string $reason, ?string $localDate): ?Result
    {
        $turn = $this->withdrawn->customerTurn($message);
        $card = $turn === null ? null : $this->withdrawn->card($turn, $message, self::INFIX);

        return $turn === null || $card === null || ! $card->ok() ? $card : $this->withdrawn->template($turn, $message, self::INFIX, ReplyPendingTemplate::NAME, $card);
    }
}
