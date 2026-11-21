<?php

namespace App\Domain\Rooms\Outbound\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\Resend\ResendJudgments;
use App\Domain\Rooms\RoomMessage;

/**
 * Úsudek řekl „stáhnout“ (#199, cesty 2 a 3): zprávu, nad kterou úsudek čeká ({@see ResendJudgments}), znovu
 * neposlat. Posune jen verzi zprávy, tím úsudek uzavře, a zpráva už nikdy neodejde naslepo.
 *
 * Stav zůstane `unknown` (moje rozhodnutí, implementace): zpráva mohla dojít („díky, už to mám“) a `withdrawn` by
 * tvrdilo, že nedošla, a schovalo by ji z historie, kterou Bára se zákazníkem vidí ({@see OutboundStatus::dropped()}).
 * „Zahodil“ s důvodem zapíše do deníku ten, kdo akci volá (nástroj, nebo záloha po mlčení). Třída rizika je volná: nic neposílá ven.
 */
final readonly class WithdrawJudgedMessage implements Action, Free
{
    public function __construct(public string $messageId) {}

    public function handle(ActionContext $context): array
    {
        $message = LockedAggregate::find(RoomMessage::class, $this->messageId);
        $proposalId = app(ResendJudgments::class)->requirePending($message);
        AggregateVersion::advance($message, $message->version);

        return ['message_id' => $message->id, 'room_id' => $message->room_id, 'status' => $message->status?->value, 'proposal_id' => $proposalId];
    }
}
