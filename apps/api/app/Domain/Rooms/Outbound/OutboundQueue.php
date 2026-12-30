<?php

namespace App\Domain\Rooms\Outbound;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Rooms\Outbound\Actions\ClaimMessage;
use App\Domain\Rooms\Outbound\Actions\QueueMessage;
use App\Domain\Rooms\Outbound\Dispatch\Addressee;
use App\Domain\Rooms\Outbound\Dispatch\DispatchMessage;
use App\Support\Json\JsonObjects;
use App\Support\Tenancy\CompanyContext;

/**
 * Modul odchozích zpráv (#36) za portem {@see OutboundMessages}: složí text obsahu, zařadí
 * zprávu akcí {@see QueueMessage} se zadaným klíčem a po commitu ji předá dispečerovi. Oznámení
 * AI, strop zahajovaných zpráv a přeověření řeší až převzetí k odeslání ({@see ClaimMessage}).
 * Nic neodesílá v transakci volajícího (kontrakt portu).
 */
final readonly class OutboundQueue implements OutboundMessages
{
    public function __construct(private Actions $actions) {}

    public function send(Actor $actor, OutboundMessage $message, string $idempotencyKey): Result
    {
        try {
            // Ve firmě zprávy a pro jejího příjemce: šablona čte znění schválené firmou a dohodu o tónu s tím člověkem (#56).
            $body = CompanyContext::run($message->companyId, fn (): string => $message->content->text(
                $message->persona,
                Addressee::recipient($message->companyId, $message->roomId, $message->replyToId)->personId,
            ));
        } catch (Rejection $rejection) {
            return $this->actions->run($actor, RefuseOutbound::content($message->roomId, null, $rejection), RefuseOutbound::key($idempotencyKey));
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
            $message->content->sendWindow(),
            $message->content->validUntil(),
            $references['template'] ?? null,
            $references['proposal_id'] ?? null,
            $references['approved_by'] ?? null,
            $message->content->author(),
            $message->when === SendWhen::WindowOpens,
            $references['author_user_id'] ?? null,
            isset($references['claims']) ? JsonObjects::canonicalUuids($references['claims']) : null,
            $references['topic'] ?? null,
            $references['link']->kind ?? null,
            $references['link']->ref ?? null,
            $message->content->heldAsAssistant(),
            $references['resend_of'] ?? null,
            $message->jobId,
            $message->jobConfirmed,
            $message->consent,
            $message->when === SendWhen::Now,
        ), $idempotencyKey);

        return DispatchMessage::afterQueued($message->companyId, $result);
    }

    public function stored(Actor $actor, array $roomIds, string $body, ?string $channel, string $idempotencyKey, bool $waitsForWindow): ?Result
    {
        $input = ['body' => $body, 'waitsForWindow' => $waitsForWindow, ...($channel === null ? [] : ['channel' => $channel])];
        $sameRoom = ['roomId' => $roomIds];

        return $this->actions->completedWith($actor, QueueMessage::class, $idempotencyKey, $input, $sameRoom)
            ?? $this->actions->rejectedWith($actor, QueueMessage::class, $idempotencyKey, $input, $sameRoom);
    }
}
