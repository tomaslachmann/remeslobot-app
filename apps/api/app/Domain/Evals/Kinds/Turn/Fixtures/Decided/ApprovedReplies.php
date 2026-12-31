<?php

namespace App\Domain\Evals\Kinds\Turn\Fixtures\Decided;

use App\Domain\Evals\Kinds\Turn\World\TurnWorld;
use App\Domain\Proposals\Commands\CustomerReply\CustomerReplyCommand;
use App\Domain\Proposals\Types\Approval\ApprovalType;
use App\Domain\Proposals\Types\SendTimeOffer;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\RoomMessage;
use RuntimeException;

/**
 * Zpráva Báry zákazníkovi, kterou řemeslník v seedu schválil na kartě ({@see DecidedCards}): zařadí se do fronty jako
 * v aplikaci, neodešle se. Společné pro `fixtures.returned` a `fixtures.history`.
 */
final readonly class ApprovedReplies
{
    public function __construct(private DecidedCards $cards) {}

    /** Vrátí ID zprávy ve frontě; `$replyTo` je zpráva zákazníka, na kterou odpovídá. */
    public function queue(TurnWorld $world, string $card, string $text, InitiatedBy $initiatedBy, ?string $replyTo, string $owner): string
    {
        $call = CustomerReplyCommand::call($initiatedBy, ['text' => $text], $replyTo);
        $proposalId = $this->cards->decide($world, [
            'type' => ApprovalType::NAME,
            'payload' => ['text' => $card, 'command' => ['type' => $call->name, 'input' => $call->input]],
        ], ['decision' => 'approve', SendTimeOffer::ANSWER => SendTimeOffer::NOW], $owner);
        $id = $world->read(fn () => RoomMessage::query()->where('proposal_id', $proposalId)->where('direction', MessageDirection::Outbound)->value('id'));

        return is_string($id) ? $id : throw new RuntimeException("Schválená odpověď z `{$owner}` se nezařadila: exekutor kartu neprovedl.");
    }
}
