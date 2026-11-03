<?php

namespace App\Domain\Rooms\Outbound;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Rooms\Outbound\Actions\ClaimMessage;
use App\Domain\Rooms\Outbound\Actions\QueueMessage;
use App\Domain\Rooms\Outbound\Dispatch\DispatchMessage;
use App\Domain\Rooms\Outbound\Questions\TradesmanQuestions;

/**
 * Modul odchozích zpráv (#36) za portem {@see OutboundMessages}: složí text obsahu, zařadí
 * zprávu akcí {@see QueueMessage} se zadaným klíčem a po commitu ji předá dispečerovi. Oznámení
 * AI přidá až převzetí k odeslání ({@see ClaimMessage}). Nic neodesílá v transakci volajícího (kontrakt portu).
 *
 * Odmítnutí pevnou hranicí (strop zahajovaných zpráv) je výsledek, ne výjimka: zapíše se do
 * deníku jako „zahodil“ a řemeslník dostane otázku (rozhodnutí zakladatele 3. 11. 2026, bod 3).
 */
final readonly class OutboundQueue implements OutboundMessages
{
    public function __construct(
        private Actions $actions,
        private TradesmanQuestions $questions,
        private MessageSteps $steps,
    ) {}

    public function send(Actor $actor, OutboundMessage $message, string $idempotencyKey): Result
    {
        $companyId = $message->companyId;
        try {
            $body = $message->content->text($message->persona);
        } catch (Rejection $rejection) {
            return $this->actions->run($actor, RefuseOutbound::content($message->roomId, null, $rejection), "{$idempotencyKey}:refused");
        }
        $references = $message->content->references();
        $result = $this->actions->run($actor, new QueueMessage(
            $message->roomId,
            $message->channel,
            $message->replyToId,
            $body,
            $message->initiatedBy,
            $message->content->allowedWhenSilent(),
            $idempotencyKey,
            $references['template'] ?? null,
            $references['proposal_id'] ?? null,
            $references['approved_by'] ?? null,
        ), $idempotencyKey);

        if ($result->outcome === Outcome::RejectedHardLimit) {
            $this->steps->refused($companyId, $message->roomId, $result, $message->initiatedBy->value);
            $this->questions->limitReached($companyId, $message->roomId);
        } elseif ($result->ok() && ! $result->replayed) {
            DispatchMessage::whenDue($companyId, $result->data);
        }

        return $result;
    }
}
