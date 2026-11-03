<?php

namespace App\Domain\Rooms\Outbound\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\Ceiling\ConcernsNoCustomer;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\RoomMessage;

/**
 * Dohledání pokusu `$attempt` u poskytovatele výsledek neukázalo: započte se, zpráva zůstane
 * `unknown` a znovu se naslepo neposílá. Po posledním dohledání se dispečer zeptá řemeslníka.
 */
final readonly class RecordLookup implements Action, ConcernsNoCustomer, ConfirmUntilGranted
{
    public function __construct(public string $messageId, public int $attempt) {}

    public function handle(ActionContext $context): array
    {
        $message = LockedAggregate::find(RoomMessage::class, $this->messageId);

        if ($message->attempt !== $this->attempt || $message->status !== OutboundStatus::Unknown) {
            return ['lookups' => $message->lookups, 'applied' => false];
        }
        AggregateVersion::advance($message, $message->version);
        $message->fill(['lookups' => $message->lookups + 1])->save();

        return ['lookups' => $message->lookups, 'applied' => true];
    }
}
