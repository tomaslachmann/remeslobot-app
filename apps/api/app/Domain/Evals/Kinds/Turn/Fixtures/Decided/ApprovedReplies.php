<?php

namespace App\Domain\Evals\Kinds\Turn\Fixtures\Decided;

use App\Domain\Evals\Kinds\Turn\World\TurnWorld;
use App\Domain\Proposals\Commands\CustomerReply\Contents\OwnText\OwnTextReply;
use App\Domain\Proposals\Commands\CustomerReply\CustomerReplyCommand;
use App\Domain\Proposals\Types\Approval\ApprovalType;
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

    /**
     * Vrátí ID zprávy ve frontě; `$replyTo` je zpráva zákazníka, na kterou odpovídá.
     *
     * @param  list<array<string, mixed>>  $claims  tvrzení zprávy; s nimi jde jako vlastní text Báry ke schválení
     */
    public function queue(TurnWorld $world, string $card, string $text, InitiatedBy $initiatedBy, ?string $replyTo, string $owner, array $claims = []): string
    {
        $call = $claims === []
            ? CustomerReplyCommand::call($initiatedBy, ['text' => $text], $replyTo)
            : CustomerReplyCommand::call($initiatedBy, ['text' => $text, 'claims' => $claims], $replyTo, OwnTextReply::NAME);
        $proposalId = $this->cards->decide($world, [
            'type' => ApprovalType::NAME,
            'payload' => ['text' => $card, 'command' => ['type' => $call->name, 'input' => $call->input]],
        ], ['decision' => 'approve'], $owner);
        $id = $world->read(fn () => RoomMessage::query()->where('proposal_id', $proposalId)->where('direction', MessageDirection::Outbound)->value('id'));

        return is_string($id) ? $id : throw new RuntimeException("Schválená odpověď z `{$owner}` se nezařadila: exekutor kartu neprovedl.");
    }
}
